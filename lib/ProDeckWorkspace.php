<?php
declare(strict_types=1);
/**
 * ProDeck Workspace UI Shell（V4 分层）
 *
 * 仅提供 ProDeck 工作台的只读概览投影，真实项目存储与操作仍由 lib/ProDeck.php（Native Driver）负责，
 * 供 Flow 契约 `ui.shell / ui.renderer` 与后台控制中心展示使用。
 */

require_once __DIR__ . '/ProDeck.php';

if (!function_exists('prodeck_workspace_summary')) {
    /**
     * @return array<string,mixed>
     */
    function prodeck_workspace_summary(): array
    {
        try {
            rh_ensure();
            $projects = rh_projects();
        } catch (\Throwable $e) {
            return ['ok' => false, 'pack' => 'prodeck', 'error' => $e->getMessage(), 'projects' => 0];
        }
        $public = 0;
        $dynamic = 0;
        foreach ($projects as $p) {
            if (($p['visibility'] ?? 'public') === 'public') $public++;
            if (($p['kind'] ?? 'static') === 'dynamic') $dynamic++;
        }
        return [
            'ok'       => true,
            'pack'     => 'prodeck',
            'projects' => count($projects),
            'public'   => $public,
            'dynamic'  => $dynamic,
        ];
    }
}
