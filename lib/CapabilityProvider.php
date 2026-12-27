<?php
declare(strict_types=1);
/**
 * CapabilityProvider — 业务域能力提供者注册与优雅降级路由（Platform v3）
 *
 * 解决「OpenFlow 原生轻量实现 vs 选配 Flow/Studio 插件接管」的平滑切换：
 *  - 插件关闭时 → 自动走 native 默认实现（或返回 unavailable 温和提示），绝不报错
 *  - 插件开启时 → 按 priority 高者接管该业务能力槽（如 billing 由 payflow-commerce 接管）
 *  - 接管方执行异常或返回 ['fallback' => true] 时 → 自动无缝降级到下一个低优先级提供者
 */

class CapabilityProvider
{
    /** 标准业务能力槽定义（全平台单一清单） */
    public const SLOTS = [
        'billing'         => ['label' => '收款与订阅',       'area' => 'sales',       'recommended' => 'payflow-commerce'],
        'landing'         => ['label' => '投放落地页工场',   'area' => 'touch',       'recommended' => 'websflow-builder'],
        'ma_cdp'          => ['label' => '全域 CDP 与 AI MA', 'area' => 'personalize', 'recommended' => 'userloop-engine'],
        'intelligence'    => ['label' => '外部情报洞察',     'area' => 'insight',     'recommended' => 'insight-flow'],
        'geo_content'     => ['label' => 'GEO 批量内容产线', 'area' => 'touch',       'recommended' => 'mflow-geo'],
        'courses'         => ['label' => '课程与训练营交付', 'area' => 'touch',       'recommended' => 'learnflow-academy'],
        'video_content'   => ['label' => '视频转文章/幻灯片', 'area' => 'touch',       'recommended' => 'conflow-bridge'],
        'content_io'      => ['label' => '内容双向导入/导出（Litmus）', 'area' => 'touch', 'recommended' => 'conflow-bridge'],
        'email_outreach'  => ['label' => '邮件外联与智能起草', 'area' => 'personalize', 'recommended' => 'connector-linkto'],
        'notify_approval' => ['label' => '通知预览与发布确认', 'area' => 'studio',    'recommended' => 'connector-linkto'],
        'knowledge_sync'  => ['label' => '知识库与输入法联动', 'area' => 'studio',    'recommended' => 'connector-liana'],
        'web_clip'        => ['label' => '网页剪藏来源入库',   'area' => 'touch',     'recommended' => 'connector-zerozen'],
    ];

    /** @var array<string, list<array{provider:string,priority:int,handler:callable,meta:array}>> */
    private static array $providers = [];

    public static function reset(): void
    {
        self::$providers = [];
    }

    /**
     * 为某能力槽注册提供者。
     * 惯例：OpenFlow 原生轻量实现用 priority = 10；选配 Flow/Studio 插件用 priority = 50+。
     */
    public static function register(string $slot, string $providerId, callable $handler, int $priority = 50, array $meta = []): void
    {
        $slot = trim($slot);
        if ($slot === '' || $providerId === '') return;
        $list = self::$providers[$slot] ?? [];
        // 同 provider 覆盖更新
        $list = array_values(array_filter($list, fn(array $p) => $p['provider'] !== $providerId));
        $list[] = [
            'provider' => $providerId,
            'priority' => $priority,
            'handler'  => $handler,
            'meta'     => $meta,
        ];
        usort($list, fn(array $a, array $b) => $b['priority'] <=> $a['priority']);
        self::$providers[$slot] = $list;
    }

    /** 注销某个插件占用的全部能力槽（禁用插件时调用） */
    public static function unregisterProvider(string $providerId): void
    {
        foreach (self::$providers as $slot => $list) {
            self::$providers[$slot] = array_values(array_filter($list, fn(array $p) => $p['provider'] !== $providerId));
        }
    }

    /** 解析当前生效的最高优先级提供者 */
    public static function active(string $slot): ?array
    {
        $list = self::$providers[$slot] ?? [];
        return $list[0] ?? null;
    }

    /** 检查某能力槽是否已有至少一个注册提供者 */
    public static function has(string $slot): bool
    {
        return self::active($slot) !== null;
    }

    /**
     * 调度能力动作，支持自动降级回退。
     *
     * @return array{ok:bool,provider:string,degraded:bool,data?:mixed,error?:string}
     */
    public static function dispatch(string $slot, string $action, array $payload = []): array
    {
        $list = self::$providers[$slot] ?? [];
        if (!$list) {
            return ['ok' => false, 'provider' => 'none', 'degraded' => false, 'error' => "能力槽 {$slot} 暂无可用提供者"];
        }

        $degraded = false;
        $lastErr = '';
        foreach ($list as $idx => $entry) {
            try {
                $res = call_user_func($entry['handler'], $action, $payload);
                if (is_array($res) && !empty($res['fallback'])) {
                    $degraded = true;
                    $lastErr = (string)($res['error'] ?? '请求降级');
                    continue;
                }
                if (is_array($res) && isset($res['ok'])) {
                    return [
                        'ok'       => (bool)$res['ok'],
                        'provider' => $entry['provider'],
                        'degraded' => $degraded || $idx > 0,
                        'data'     => $res['data'] ?? $res,
                        'error'    => (string)($res['error'] ?? ''),
                    ];
                }
                return [
                    'ok'       => true,
                    'provider' => $entry['provider'],
                    'degraded' => $degraded || $idx > 0,
                    'data'     => $res,
                ];
            } catch (\Throwable $e) {
                $degraded = true;
                $lastErr = $e->getMessage();
            }
        }

        return [
            'ok'       => false,
            'provider' => $list[0]['provider'],
            'degraded' => $degraded,
            'error'    => $lastErr ?: '全部提供者均不可用',
        ];
    }

    /** 全部能力槽当前归属状态表（供后台能力中心展示） */
    public static function status(): array
    {
        $out = [];
        foreach (self::SLOTS as $slot => $info) {
            $active = self::active($slot);
            $out[$slot] = [
                'slot'        => $slot,
                'label'       => $info['label'],
                'area'        => $info['area'],
                'recommended' => $info['recommended'],
                'active'      => $active['provider'] ?? 'native',
                'priority'    => $active['priority'] ?? 0,
                'candidates'  => array_map(fn(array $p) => $p['provider'], self::$providers[$slot] ?? []),
            ];
        }
        return $out;
    }
}
