<?php
/**
 * 动态内容与个性化 CTA 的前台加载点（第三期 · 个性化真差异）
 *
 * 由 of_footer() 统一调用：内联「当前页面 + 当前访客」已匹配的规则，并加载 assets/dynamic-content.js。
 *
 * 零开销原则：没有启用规则、也没开启内联 CTA 时，本函数什么都不输出（不读画像、不加载脚本）。
 * 规则匹配在服务端完成；曝光与点击由前端批量回报给 /api/dynamic-content.php，不在渲染路径写统计文件。
 */
if (!function_exists('of_dynamic_content')) {
    function of_dynamic_content(): void {
        if (!class_exists('DynamicContent')) {
            $lib = __DIR__ . '/../lib/DynamicContent.php';
            if (is_file($lib)) require_once $lib;
        }
        if (!class_exists('DynamicContent')) return;

        $ctaEnabled = false;
        try {
            $conv = function_exists('json_read') ? json_read(DATA_DIR . '/conversion.json') : [];
            $ctaEnabled = !empty($conv['inline_cta']['enabled']);
        } catch (\Throwable $e) {
            $ctaEnabled = false;
        }

        // 先看有没有启用规则：没有就不做画像匹配（profileParams 会读全部画像，很贵）
        $rules = [];
        try {
            $all = DynamicContent::all();
            $enabled = array_values(array_filter($all, static fn($r): bool => is_array($r) && !empty($r['enabled'])));
            if ($enabled) {
                $pageType = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''), '.php');
                $pageId = (string)($GLOBALS['OF_PAGE_ID'] ?? '');
                $rules = DynamicContent::matchingRules($pageType, $pageId, DynamicContent::getURLParams());
            }
        } catch (\Throwable $e) {
            $rules = [];
        }

        if (!$rules && !$ctaEnabled) return;

        $ver = defined('OF_SHELL_VER') ? (string)OF_SHELL_VER : '1';
        $pageType = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''), '.php');

        echo '<script type="application/json" id="of-dynamic-rules" data-page="'
            . htmlspecialchars($pageType, ENT_QUOTES) . '">'
            . json_encode(array_values($rules), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP)
            . '</script>';

        if ($ctaEnabled) {
            echo '<div class="of-cta-slot" data-of-cta hidden></div>';
        }

        echo '<script src="/assets/dynamic-content.js?v=' . htmlspecialchars($ver, ENT_QUOTES) . '" defer></script>';
    }
}
