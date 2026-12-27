<?php
declare(strict_types=1);
/**
 * OpenFlow V2 · 连接本地强 Agent（MCP & API 赋能中枢）（lib/AgentConnect.php）
 *
 * 核心原则：
 *   不重复在 PHP 后台里硬造一个弱鸡通用聊天机器人，而是把 OpenFlow 打造成
 *   Claude Code / Cursor / Codex / Antigravity / OpenClaw 等用户本地强 Agent
 *   最顺手、最安全的 MCP + API 增长操作系统后端：
 *     - 4 档最小权限作用域令牌（只读分析 / 草稿创作 / 受控提案 / 完全管理）
 *     - 一键生成各主流本地 Agent 客户端配置片段（复制即连）
 *     - 线上轻决策 × 本地强 Agent 清晰分工矩阵
 *     - 实时读取外部 Agent 的 MCP 调用审计流与提交的待拍板提案
 */

require_once __DIR__ . '/ApiKeyAuth.php';
require_once __DIR__ . '/McpGuard.php';
require_once __DIR__ . '/McpTools.php';
require_once __DIR__ . '/AuditLog.php';

/**
 * 4 档标准 Agent 安全作用域预设
 *
 * @return array<string,array<string,mixed>>
 */
function ac_scope_presets(): array {
    return [
        'ops_proposer' => [
            'id'          => 'ops_proposer',
            'label'       => '⚡ 受控运营助手（推荐）',
            'badge'       => '最安全常用',
            'permissions' => ['read', 'propose'],
            'desc'        => '可读取全站数据、客户 360°、战役与 Offer，并向「统一拍板台」提交可执行提案（人拍板后才真发信/发券/发布），绝不越权执行。',
        ],
        'draft_creator' => [
            'id'          => 'draft_creator',
            'label'       => '✍️ 内容与画布创作者',
            'badge'       => '写草稿/建画布',
            'permissions' => ['read', 'draft'],
            'desc'        => '可写文章草稿、执行 V1 能力画布基础节点（建模板页/入选题/生成埋点）、保存 Flow、生成 SEO 环比报告，但不能直接公开发布或群发邮件。',
        ],
        'readonly_analyst' => [
            'id'          => 'readonly_analyst',
            'label'       => '📊 只读数据分析师',
            'badge'       => '纯只读',
            'permissions' => ['read'],
            'desc'        => '仅可查询营收、归因、客户 360°、SEO 报告与业务对象，零写权限，适合接入外部 BI / 复盘 Agent。',
        ],
        'full_admin' => [
            'id'          => 'full_admin',
            'label'       => '🔑 完全管理员（本人终端）',
            'badge'       => '高权限',
            'permissions' => ['admin'],
            'desc'        => '拥有全部 MCP 工具读写权限（含发布与触发流程），仅限本人受信任的本地终端使用。',
        ],
    ];
}

/**
 * 清晰呈现「线上 Web 轻能力 × 本地强 Agent（MCP）」黄金边界矩阵
 *
 * @return list<array{task:string,where:string,why:string}>
 */
function ac_boundary_matrix(): array {
    return [
        ['task' => '深度调研、批量写稿/改版、多维归因复盘、插件/模板开发', 'where' => '本地强 Agent（MCP / CLI）', 'why' => '直接复用你已付费的 Claude / Codex / Cursor 顶级模型与本地文件上下文，不重复造弱鸡内置 Agent'],
        ['task' => '意图→能力画布编排、节点基础执行、一键保存 Flow/Loop', 'where' => '双端互通（Web 画布 ⇄ MCP）', 'why' => '在 Web 点几下就能上手，也能让本地 Agent 调 canvas_* 工具批量搭建'],
        ['task' => '高风险外发拍板、草稿 Diff 审阅、视觉预览、效果倒计时回流', 'where' => 'OpenFlow 线上 Web 控制台', 'why' => '人类必须掌管「验收台」与「刹车闸门」；本地 Agent 只能提议，人拍板才真实执行'],
        ['task' => '改写标题、补全 SEO Meta、指标异常一句解读', 'where' => '线上嵌入式微 AI（<3s）', 'why' => '贴合当前表单控件、秒级返回，无需开聊天窗口'],
    ];
}

function ac_site_url(): string {
    $u = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', ''), '/') : '';
    if ($u === '' && !empty($_SERVER['HTTP_HOST'])) {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $u = $scheme . '://' . (string)$_SERVER['HTTP_HOST'];
    }
    return $u !== '' ? $u : 'https://your-openflow-domain.com';
}

/**
 * 为主流本地 Agent 客户端生成 1-Click 即用配置片段
 *
 * @return array<string,array{label:string,format:string,snippet:string,hint:string}>
 */
function ac_client_configs(string $token, string $siteUrl = ''): array {
    $base = rtrim($siteUrl !== '' ? $siteUrl : ac_site_url(), '/');
    $mcpUrl = $base . '/mcp-server.php';
    $masked = $token !== '' ? $token : '<YOUR_OPENFLOW_AGENT_TOKEN>';

    $cursorJson = json_encode([
        'mcpServers' => [
            'openflow' => [
                'url'     => $mcpUrl,
                'headers' => [
                    'Authorization' => 'Bearer ' . $masked,
                ],
            ],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

    $codexToml = "[mcp_servers.openflow]\n"
        . "url = \"{$mcpUrl}\"\n"
        . "http_headers = { Authorization = \"Bearer {$masked}\" }\n";

    $claudeCmd = "claude mcp add --transport http openflow \"{$mcpUrl}\" --header \"Authorization: Bearer {$masked}\"";

    $curlCmd = "curl -sS -X POST \"{$mcpUrl}\" \\\n"
        . "  -H \"Authorization: Bearer {$masked}\" \\\n"
        . "  -H \"Content-Type: application/json\" \\\n"
        . "  -d '{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/list\"}'";

    return [
        'claude_code' => [
            'label'   => 'Claude Code CLI',
            'format'  => 'bash',
            'snippet' => $claudeCmd,
            'hint'    => '在终端运行一次即可接入全部授权 MCP 工具与增长剧本 Prompts',
        ],
        'cursor_antigravity' => [
            'label'   => 'Cursor / Antigravity / Windsurf',
            'format'  => 'json',
            'snippet' => (string)$cursorJson,
            'hint'    => '粘贴到 ~/.cursor/mcp.json 或客户端 MCP 配置中',
        ],
        'codex' => [
            'label'   => 'OpenAI Codex CLI',
            'format'  => 'toml',
            'snippet' => $codexToml,
            'hint'    => '粘贴到 ~/.codex/config.toml',
        ],
        'http_rest' => [
            'label'   => 'OpenClaw / 通用 HTTP MCP 验证',
            'format'  => 'bash',
            'snippet' => $curlCmd,
            'hint'    => '验证连通性并列出当前令牌有权调用的 MCP 工具清单',
        ],
    ];
}

/**
 * 签发一个带安全作用域的本地 Agent 连接令牌（底层复用于 ApiKeyAuth）
 *
 * @return array<string,mixed>
 */
function ac_issue_agent_token(string $name, string $presetId = 'ops_proposer', int $expireDays = 90): array {
    $presets = ac_scope_presets();
    $preset = $presets[$presetId] ?? $presets['ops_proposer'];
    $cleanName = trim($name) !== '' ? trim($name) : ('本地 Agent · ' . $preset['badge']);
    $expiresAt = $expireDays > 0 ? date('Y-m-d H:i:s', time() + $expireDays * 86400) : '';

    // V5 工作空间独立配额：签发 Agent / MCP 令牌占用 mcp_tokens 配额
    $ofWsId = function_exists('workspace_current_id') ? workspace_current_id() : '';
    $ofQuotaConsumed = false;
    if ($ofWsId !== '' && function_exists('workspace_quota_consume')) {
        $ofQ = workspace_quota_consume(null, 'mcp_tokens', 1);
        if (empty($ofQ['ok'])) {
            return ['ok' => false, 'error' => 'quota_exceeded', 'resource' => 'mcp_tokens', 'quota' => $ofQ];
        }
        $ofQuotaConsumed = true;
    }

    try {
        $key = ApiKeyAuth::create([
            'name'        => '[MCP] ' . $cleanName,
            'permissions' => $preset['permissions'],
            'rate_limit'  => 120,
            'expires_at'  => $expiresAt,
        ]);
    } catch (\Throwable $e) {
        if ($ofQuotaConsumed && function_exists('workspace_quota_release')) {
            workspace_quota_release(null, 'mcp_tokens', 1);
        }
        throw $e;
    }

    // V5 公测漏斗：工作空间首次签发本地 Agent / MCP 令牌 → agent_connected
    if ($ofQuotaConsumed) {
        try {
            if (!function_exists('launch_telemetry_track')) require_once __DIR__ . '/LaunchTelemetry.php';
            launch_telemetry_track($ofWsId, 'agent_connected', [
                'source' => 'mcp_token',
                'token_id' => (string)($key['id'] ?? ''),
                'preset' => (string)$preset['id'],
            ]);
        } catch (\Throwable $e) {}
    }

    // 计算此令牌实际可见的工具数
    $visibleTools = mcp_filter_tools(mcp_tools(), ['permissions' => $preset['permissions']]);

    return [
        'ok'             => true,
        'key_id'         => (string)$key['id'],
        'name'           => (string)$key['name'],
        'preset'         => $preset['id'],
        'permissions'    => $preset['permissions'],
        'token'          => (string)$key['key'],
        'expires_at'     => $expiresAt,
        'visible_tools'  => count($visibleTools),
        'client_configs' => ac_client_configs((string)$key['key']),
    ];
}

/**
 * 列出已签发的本地 Agent 令牌（脱敏，不回显明文完整 key）
 *
 * @return list<array<string,mixed>>
 */
function ac_list_agent_tokens(): array {
    $out = [];
    foreach (ApiKeyAuth::allKeys() as $k) {
        if (!is_array($k)) continue;
        $perms = (array)($k['permissions'] ?? []);
        $rawKey = (string)($k['key'] ?? '');
        $out[] = [
            'id'            => (string)($k['id'] ?? ''),
            'name'          => (string)($k['name'] ?? ''),
            'key_prefix'    => $rawKey !== '' ? (substr($rawKey, 0, 8) . '…' . substr($rawKey, -4)) : '',
            'permissions'   => $perms,
            'visible_tools' => count(mcp_filter_tools(mcp_tools(), ['permissions' => $perms])),
            'enabled'       => !empty($k['enabled']),
            'request_count' => (int)($k['request_count'] ?? 0),
            'last_used'     => (string)($k['last_used'] ?? ''),
            'expires_at'    => (string)($k['expires_at'] ?? ''),
            'created_at'    => (string)($k['created_at'] ?? ''),
        ];
    }
    usort($out, static fn(array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));
    return $out;
}

/**
 * 读取最近外部 Agent 的 MCP 调用审计流
 *
 * @return list<array<string,mixed>>
 */
function ac_recent_mcp_audit(int $limit = 15): array {
    $logs = class_exists('AuditLog') ? AuditLog::all() : [];
    $limit = max(1, $limit);
    $out = [];
    foreach (array_reverse($logs) as $row) {
        if (!is_array($row)) continue;
        $act = (string)($row['action'] ?? '');
        $cat = (string)($row['category'] ?? '');
        if ($cat !== 'mcp' && stripos($act, 'mcp') !== 0) continue;
        $out[] = [
            'time'   => (string)($row['timestamp'] ?? ($row['time'] ?? ($row['created_at'] ?? ''))),
            'action' => $act,
            'user'   => (string)($row['user'] ?? ($row['actor'] ?? 'mcp')),
            'detail' => $row['details'] ?? ($row['detail'] ?? ($row['meta'] ?? [])),
        ];
        if (count($out) >= $limit) break;
    }
    return $out;
}
