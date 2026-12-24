<?php
declare(strict_types=1);
/**
 * AiGateway —— OpenFlow Platform v3 统一 AI 网关（OpenAI 兼容）
 *
 * 解决多产品各自配置 API Key 与失控烧钱问题：
 *  1. 鉴权收口（Fail-Closed）：支持 ForwardAuth 签名头 / 插件 Bearer Token（校验插件启用与权限）/ 管理员会话
 *  2. 预算与记账：复用 lib/AiBudget.php 全局保险丝 + 独立按 (tenant_id, plugin_id) 记账与插件级日限额
 *  3. 协议兼容：直接接收 OpenAI Chat Completions 载荷并返回标准 chat.completion JSON（任何 Python/TS/Go 插件指向 base_url 即可零改造接入）
 */

require_once __DIR__ . '/AiBudget.php';
require_once __DIR__ . '/AiCenter.php';
require_once __DIR__ . '/FamilyBridge.php';
require_once __DIR__ . '/PluginSystem.php';

class AiGateway
{
    public static function ledgerFile(): string
    {
        return DATA_DIR . '/ai-proxy-usage.json';
    }

    /**
     * 校验调用方身份与插件权限（默认拒绝）
     *
     * @param array<string,mixed> $server
     * @return array{ok:bool,status:int,auth_mode?:string,tenant_id?:string,plugin_id?:string,role?:string,error?:string}
     */
    public static function authenticate(array $server): array
    {
        $pluginId = preg_replace('/[^a-z0-9_-]/i', '', (string)($server['HTTP_X_OPENFLOW_PLUGIN_ID'] ?? '')) ?? '';
        $tenantHdr = preg_replace('/[^a-z0-9_-]/i', '', (string)($server['HTTP_X_OPENFLOW_TENANT'] ?? '')) ?? '';

        // 1) ForwardAuth 签名头（由 Caddy 网关签发；兼容 HTTP_X_OPENFLOW_* 与 X-OpenFlow-* 两种键名）
        $normHeaders = [];
        foreach ($server as $k => $v) {
            if (!is_scalar($v)) continue;
            $lk = strtolower($k);
            if (str_starts_with($lk, 'http_x_openflow_')) {
                $normHeaders[str_replace('_', '-', substr($lk, 5))] = (string)$v;
            } elseif (str_starts_with($lk, 'x-openflow-')) {
                $normHeaders[$lk] = (string)$v;
            }
        }
        if ($normHeaders && FamilyBridge::verifyActorHeaders($normHeaders)) {
            if ($pluginId !== '' && !self::isPluginAllowed($pluginId, $err)) {
                return ['ok' => false, 'status' => 403, 'error' => $err];
            }
            $faTenant = preg_replace('/[^a-z0-9_-]/i', '', (string)($normHeaders['x-openflow-tenant'] ?? '')) ?? '';
            return [
                'ok'        => true,
                'status'    => 200,
                'auth_mode' => 'forward_auth',
                'tenant_id' => $faTenant !== '' ? $faTenant : ($tenantHdr ?: 'default'),
                'plugin_id' => $pluginId !== '' ? $pluginId : 'gateway',
                'role'      => (string)($normHeaders['x-openflow-role'] ?? 'admin'),
            ];
        }

        // 2) Service 插件 Bearer Token + X-OpenFlow-Plugin-Id
        $authHdr = (string)($server['HTTP_AUTHORIZATION'] ?? '');
        if (str_starts_with($authHdr, 'Bearer ')) {
            $token = trim(substr($authHdr, 7));
            if ($token === '') {
                return ['ok' => false, 'status' => 401, 'error' => '缺少 Bearer Token'];
            }
            if ($pluginId === '') {
                return ['ok' => false, 'status' => 401, 'error' => '插件调用必须提供 X-OpenFlow-Plugin-Id 请求头'];
            }
            if (!self::isPluginAllowed($pluginId, $err)) {
                return ['ok' => false, 'status' => 403, 'error' => $err];
            }
            $cfg = FamilyBridge::config($pluginId);
            $candidates = array_values(array_filter([
                (string)($cfg['secret'] ?? ''),
                (string)($cfg['api_token'] ?? ''),
                FamilyBridge::internalAuthSecret(),
            ], static fn(string $v): bool => $v !== ''));
            $matched = false;
            foreach ($candidates as $cand) {
                if (hash_equals($cand, $token)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return ['ok' => false, 'status' => 401, 'error' => 'AI Gateway 令牌校验失败'];
            }
            return [
                'ok'        => true,
                'status'    => 200,
                'auth_mode' => 'plugin_token',
                'tenant_id' => $tenantHdr !== '' ? $tenantHdr : 'default',
                'plugin_id' => $pluginId,
                'role'      => 'plugin',
            ];
        }

        // 3) 已登录管理员会话
        if (function_exists('is_logged_in') && is_logged_in()) {
            return [
                'ok'        => true,
                'status'    => 200,
                'auth_mode' => 'admin_session',
                'tenant_id' => $tenantHdr !== '' ? $tenantHdr : 'default',
                'plugin_id' => $pluginId !== '' ? $pluginId : 'admin',
                'role'      => 'admin',
            ];
        }

        return ['ok' => false, 'status' => 401, 'error' => '未授权访问 AI Gateway（需要管理员会话、ForwardAuth 签名或插件 Bearer Token）'];
    }

    /** 校验插件是否已启用且具备调用 AI Gateway 的权限 */
    private static function isPluginAllowed(string $pluginId, ?string &$error = null): bool
    {
        PluginSystem::load_plugins();
        $plugins = PluginSystem::get_plugins();
        if (!isset($plugins[$pluginId]) || empty($plugins[$pluginId]['enabled'])) {
            $error = '插件未安装或已关闭：' . $pluginId;
            return false;
        }
        $hasPerm = PluginSystem::plugin_can($pluginId, 'ai.proxy')
            || PluginSystem::plugin_can($pluginId, 'http')
            || PluginSystem::plugin_can($pluginId, 'network')
            || PluginSystem::plugin_can($pluginId, 'ai');
        if (!$hasPerm) {
            $error = '插件缺少 ai.proxy / network 权限：' . $pluginId;
            return false;
        }
        return true;
    }

    /**
     * 检查全局预算 + (tenant_id, plugin_id) 日限额
     *
     * @return array{allowed:bool,reason:string,hint:string}
     */
    public static function checkPluginBudget(string $tenantId, string $pluginId, string $tier = 'admin'): array
    {
        $global = ai_budget_check($tier);
        if (empty($global['allowed'])) {
            return $global;
        }

        $settings = function_exists('json_read') ? json_read(DATA_DIR . '/settings.json') : [];
        $ab = is_array($settings['ai_budget'] ?? null) ? $settings['ai_budget'] : [];
        $perPlugin = is_array($ab['plugins'][$pluginId] ?? null) ? $ab['plugins'][$pluginId] : [];

        $callCap  = (int)($perPlugin['daily_call_cap'] ?? $ab['plugin_call_cap'] ?? 0);
        $tokenCap = (int)($perPlugin['daily_token_cap'] ?? $ab['plugin_token_cap'] ?? 0);
        if ($callCap <= 0 && $tokenCap <= 0) {
            return ['allowed' => true, 'reason' => '', 'hint' => ''];
        }

        $today = date('Y-m-d');
        $cur = self::usageBucket($today, $tenantId, $pluginId);
        if ($callCap > 0 && (int)$cur['calls'] >= $callCap) {
            return [
                'allowed' => false,
                'reason'  => 'plugin_call_cap',
                'hint'    => "插件 {$pluginId}（租户 {$tenantId}）今日调用次数已达上限（{$callCap}）",
            ];
        }
        if ($tokenCap > 0 && (int)$cur['tokens'] >= $tokenCap) {
            return [
                'allowed' => false,
                'reason'  => 'plugin_token_cap',
                'hint'    => "插件 {$pluginId}（租户 {$tenantId}）今日 Token 用量已达上限（{$tokenCap}）",
            ];
        }
        return ['allowed' => true, 'reason' => '', 'hint' => ''];
    }

    /**
     * 记录按 (day, tenant_id, plugin_id) 维度的调用计量
     */
    public static function recordPluginUsage(
        string $tenantId,
        string $pluginId,
        string $model,
        int $inTokens,
        int $outTokens,
        bool $ok,
        bool $alsoRecordAiBudget = false
    ): void {
        $day = date('Y-m-d');
        $key = $day . '|' . $tenantId . '|' . $pluginId;
        $inTokens = max(0, $inTokens);
        $outTokens = max(0, $outTokens);
        $cost = ai_estimate_cost($model, $inTokens, $outTokens);

        json_update(self::ledgerFile(), function (array $map) use ($key, $day, $tenantId, $pluginId, $model, $inTokens, $outTokens, $cost, $ok): array {
            $prev = is_array($map[$key] ?? null) ? $map[$key] : [
                'day'        => $day,
                'tenant_id'  => $tenantId,
                'plugin_id'  => $pluginId,
                'calls'      => 0,
                'in_tokens'  => 0,
                'out_tokens' => 0,
                'tokens'     => 0,
                'cost'       => 0.0,
                'failed'     => 0,
            ];
            $prev['calls'] = (int)$prev['calls'] + 1;
            $prev['in_tokens'] = (int)$prev['in_tokens'] + $inTokens;
            $prev['out_tokens'] = (int)$prev['out_tokens'] + $outTokens;
            $prev['tokens'] = $prev['in_tokens'] + $prev['out_tokens'];
            $prev['cost'] = round((float)$prev['cost'] + $cost, 6);
            if (!$ok) $prev['failed'] = (int)$prev['failed'] + 1;
            $prev['last_model'] = $model;
            $prev['updated_at'] = date('c');
            $map[$key] = $prev;
            return $map;
        });

        if ($alsoRecordAiBudget) {
            ai_usage_record([
                'feature'    => "plugin:{$pluginId}@{$tenantId}",
                'tier'       => 'admin',
                'provider'   => 'ai-proxy',
                'model'      => $model,
                'in_tokens'  => $inTokens,
                'out_tokens' => $outTokens,
                'cost'       => $cost,
                'ms'         => 0,
                'ok'         => $ok,
                'error'      => '',
            ]);
        }
    }

    /** @return array<string,mixed> */
    public static function usageBucket(string $day, string $tenantId, string $pluginId): array
    {
        $map = json_read(self::ledgerFile());
        $key = $day . '|' . $tenantId . '|' . $pluginId;
        return is_array($map[$key] ?? null) ? $map[$key] : [
            'day' => $day, 'tenant_id' => $tenantId, 'plugin_id' => $pluginId,
            'calls' => 0, 'in_tokens' => 0, 'out_tokens' => 0, 'tokens' => 0, 'cost' => 0.0, 'failed' => 0,
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function listUsage(string $tenantId = '', string $pluginId = ''): array
    {
        $map = json_read(self::ledgerFile());
        $out = [];
        foreach ($map as $row) {
            if (!is_array($row)) continue;
            if ($tenantId !== '' && (string)($row['tenant_id'] ?? '') !== $tenantId) continue;
            if ($pluginId !== '' && (string)($row['plugin_id'] ?? '') !== $pluginId) continue;
            $out[] = $row;
        }
        usort($out, static fn(array $a, array $b): int => strcmp((string)($b['updated_at'] ?? ''), (string)($a['updated_at'] ?? '')));
        return $out;
    }

    /**
     * 列出当前可用模型（严格脱敏，绝不回传 api_key）
     *
     * @return array<string,mixed>
     */
    public static function listModels(): array
    {
        $data = [];
        foreach (AiCenter::providers() as $p) {
            if (!is_array($p) || empty($p['enabled']) || empty($p['api_key'])) continue;
            $m = (string)($p['model'] ?? '');
            if ($m === '') continue;
            $data[] = [
                'id'       => $m,
                'object'   => 'model',
                'owned_by' => (string)($p['id'] ?? 'openflow'),
            ];
        }
        return ['object' => 'list', 'data' => $data];
    }

    /**
     * 处理 OpenAI 兼容 Chat Completions 请求
     *
     * @param array<string,mixed> $req
     * @param array<string,mixed> $ctx
     * @param callable|null $transport 可注入底层执行器（用于单测或自定义供应商）
     * @return array{status:int,body:array<string,mixed>}
     */
    public static function chatCompletions(array $req, array $ctx, ?callable $transport = null): array
    {
        $messages = $req['messages'] ?? null;
        if (!is_array($messages) || !$messages) {
            return [
                'status' => 400,
                'body'   => ['error' => ['message' => 'messages 必须为非空数组', 'type' => 'invalid_request_error']],
            ];
        }

        $tenantId = (string)($ctx['tenant_id'] ?? 'default');
        $pluginId = (string)($ctx['plugin_id'] ?? 'admin');
        $rawTier = (string)($req['tier'] ?? 'admin');
        $tier = in_array($rawTier, ['public', 'admin', 'batch'], true) ? $rawTier : 'admin';

        // 预算闸门检查
        $gate = self::checkPluginBudget($tenantId, $pluginId, $tier);
        if (empty($gate['allowed'])) {
            return [
                'status' => 429,
                'body'   => ['error' => [
                    'message' => (string)$gate['hint'],
                    'type'    => 'rate_limit_error',
                    'code'    => (string)$gate['reason'],
                ]],
            ];
        }

        // 拆分 system / history / user
        $systemParts = [];
        $turns = [];
        foreach ($messages as $m) {
            if (!is_array($m)) continue;
            $role = strtolower(trim((string)($m['role'] ?? 'user')));
            $content = is_string($m['content'] ?? null) ? $m['content'] : (string)json_encode($m['content'] ?? '', JSON_UNESCAPED_UNICODE);
            if ($role === 'system' || $role === 'developer') {
                $systemParts[] = $content;
            } else {
                $turns[] = ['role' => $role === 'assistant' ? 'assistant' : 'user', 'content' => $content];
            }
        }
        if (!$turns) {
            return [
                'status' => 400,
                'body'   => ['error' => ['message' => 'messages 中至少需要一条 user 消息', 'type' => 'invalid_request_error']],
            ];
        }
        $last = array_pop($turns);
        $system = implode("\n\n", $systemParts);
        $user = (string)$last['content'];

        $defaultProv = AiCenter::defaultProvider();
        $model = trim((string)($req['model'] ?? ($defaultProv['model'] ?? 'gpt-4o')));
        $wantJson = is_array($req['response_format'] ?? null) && (($req['response_format']['type'] ?? '') === 'json_object');
        $feature = "plugin:{$pluginId}@{$tenantId}";

        $opts = [
            'model'       => $model,
            'json'        => $wantJson,
            'feature'     => $feature,
            'tier'        => $tier,
            'history'     => $turns,
        ];
        if (isset($req['temperature']) && is_numeric($req['temperature'])) {
            $opts['temperature'] = (float)$req['temperature'];
        }
        if (isset($req['max_tokens']) && is_numeric($req['max_tokens'])) {
            $opts['max_tokens'] = max(1, (int)$req['max_tokens']);
        }

        $usedCustomTransport = ($transport !== null);
        if ($usedCustomTransport) {
            $r = (array)$transport($system, $user, $opts);
        } else {
            $r = AiCenter::chat($system, $user, $opts + ['feature' => $feature]);
        }

        if (empty($r['ok'])) {
            $inEst = (int)($r['in_tokens'] ?? 0);
            $outEst = (int)($r['out_tokens'] ?? 0);
            self::recordPluginUsage($tenantId, $pluginId, $model, $inEst, $outEst, false, $usedCustomTransport);
            $status = !empty($r['budget_exceeded']) ? 429 : 502;
            return [
                'status' => $status,
                'body'   => ['error' => [
                    'message' => (string)($r['error'] ?? '上游 AI 调用失败'),
                    'type'    => $status === 429 ? 'rate_limit_error' : 'upstream_error',
                ]],
            ];
        }

        $text = (string)($r['text'] ?? '');
        $inTok = (int)($r['in_tokens'] ?? max(1, (int)ceil(mb_strlen($system . $user) / 3)));
        $outTok = (int)($r['out_tokens'] ?? max(1, (int)ceil(mb_strlen($text) / 3)));
        self::recordPluginUsage($tenantId, $pluginId, $model, $inTok, $outTok, true, $usedCustomTransport);

        return [
            'status' => 200,
            'body'   => [
                'id'      => 'chatcmpl-of-' . bin2hex(random_bytes(8)),
                'object'  => 'chat.completion',
                'created' => time(),
                'model'   => $model,
                'choices' => [[
                    'index'         => 0,
                    'message'       => ['role' => 'assistant', 'content' => $text],
                    'finish_reason' => 'stop',
                ]],
                'usage'   => [
                    'prompt_tokens'     => $inTok,
                    'completion_tokens' => $outTok,
                    'total_tokens'      => $inTok + $outTok,
                ],
                'x_openflow' => [
                    'tenant_id' => $tenantId,
                    'plugin_id' => $pluginId,
                    'feature'   => $feature,
                ],
            ],
        ];
    }
}
