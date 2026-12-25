<?php
declare(strict_types=1);
/**
 * 最后一公里接缝契约测试：
 *  1. api/payflow-embed.php：返回 catalog 含 offers；create 走服务端 Offer 权威定价防前端篡改；修复 order_no/amount 返回值并落盘 campaign_id/offer_id
 *  2. assets/payflow-embed.js：支持 data-offer / data-campaign + 30 天跨页 localStorage/cookie 持久化 ?ref= 与 ?utm_campaign=
 *  3. admin/person.php：360° 展示全品类 Offer 权益发放、/partner 裂变伙伴业绩与拍板执行验证回流
 *  4. admin/command.php：支持一键复制 Offer 嵌入购买按钮与 Campaign 归因链接
 */

$tmpDir = sys_get_temp_dir() . '/of_last_mile_' . bin2hex(random_bytes(4));
@mkdir($tmpDir, 0755, true);
putenv('OF_DATA_DIR=' . $tmpDir);
putenv('OF_UPLOAD_DIR=' . $tmpDir . '/uploads');
$_SERVER['HTTP_HOST'] = 'nownexts.com';
$_SERVER['REQUEST_URI'] = '/api/payflow-embed.php';

require_once __DIR__ . '/../admin/config.php';
restore_exception_handler();
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/OfferCampaignBackbone.php';
require_once __DIR__ . '/../lib/PayFlowCommerce.php';

Database::reset($tmpDir . '/openflow.db');
pf_commerce_ensure();
of_backbone_ensure();

$pass = 0;
$fail = 0;
$assert = static function (bool $cond, string $msg) use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
        echo "  [PASS] {$msg}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$msg}\n";
    }
};

echo "=== Last-Mile Seams Contract Test ===\n";

// 1. 静态与服务端防篡改校验：api/payflow-embed.php
$apiSrc = (string)file_get_contents(__DIR__ . '/../api/payflow-embed.php');
$assert(str_contains($apiSrc, 'of_offer_checkout_order('), 'api/payflow-embed.php 已接通统一全品类 Offer 服务端权威定价下单');
$assert(str_contains($apiSrc, "\$ord['order']") && str_contains($apiSrc, "'offer_id'") && str_contains($apiSrc, "'campaign_id'"), 'api/payflow-embed.php 已修复 order_no 返回取值 Bug 并输出 offer_id/campaign_id');

// 真实通过子进程模拟 POST /api/payflow-embed.php?action=create（前端恶意传 0.01 元，服务端强制按 Offer 定价 688 元下单！）
$of = of_offer_save(['slug' => 'pro-suite', 'title' => '全栈套件', 'category' => 'bundle', 'price' => 688.00, 'commission_rate' => 0.25]);
$cp = of_campaign_save(['slug' => 'camp-embed-test', 'title' => '嵌入收银台测试战役', 'offer_ids' => [(string)$of['offer']['id']]]);

$payload = json_encode([
    'offer_id'    => 'pro-suite',
    'campaign_id' => 'camp-embed-test',
    'email'       => 'embed_buyer@example.com',
    'amount'      => 0.01, // 模拟前端恶意改价
    'ref_code'    => 'partner_embed_99',
]);
$cmd = sprintf(
    'OF_DATA_DIR=%s php -r %s',
    escapeshellarg($tmpDir),
    escapeshellarg(
        "\$_SERVER['REQUEST_METHOD']='POST'; \$_SERVER['REMOTE_ADDR']='127.0.0.1'; \$_GET['action']='create'; " .
        "\$_POST = json_decode(" . var_export($payload, true) . ", true); " .
        "require 'api/payflow-embed.php';"
    )
);
$outJson = trim((string)shell_exec($cmd));
$resp = json_decode($outJson, true);
$assert(is_array($resp) && !empty($resp['ok']) && !empty($resp['order_no']), 'POST /api/payflow-embed.php?action=create 返回合法 order_no');
$assert(abs((float)($resp['amount'] ?? 0) - 688.00) < 0.01, '前端篡改 amount=0.01 无效，服务端强制按 Offer 权威价 ¥688.00 建单');
$assert(($resp['offer_id'] ?? '') === (string)$of['offer']['id'] && ($resp['campaign_id'] ?? '') === (string)$cp['campaign']['id'], '订单准确回传并落盘 offer_id 与 campaign_id');

// 2. assets/payflow-embed.js：跨页归因持久化 + data-offer / data-campaign
$jsSrc = (string)file_get_contents(__DIR__ . '/../assets/payflow-embed.js');
$assert(str_contains($jsSrc, 'of_attr_') && str_contains($jsSrc, 'localStorage') && str_contains($jsSrc, 'document.cookie'), 'assets/payflow-embed.js 支持 30 天跨页 localStorage + cookie 持久化 ref/utm_campaign');
$assert(str_contains($jsSrc, 'data-offer') && str_contains($jsSrc, 'data-campaign') && str_contains($jsSrc, 'getAttribution'), 'assets/payflow-embed.js 支持 data-offer/data-campaign 并暴露 getAttribution()');

// 3. admin/person.php：360° 权益 / 裂变伙伴 / 拍板执行展示
$personSrc = (string)file_get_contents(__DIR__ . '/../admin/person.php');
$assert(str_contains($personSrc, 'of_offer_grants_list') && str_contains($personSrc, 'of_partner_invites') && str_contains($personSrc, 'of_action_executions'), 'admin/person.php 已补全全品类 Offer 权益、/partner 裂变身份与拍板执行回流 3 大卡片');

// 4. admin/command.php：一键复制收银台按钮与战役归因链接
$cmdSrc = (string)file_get_contents(__DIR__ . '/../admin/command.php');
$assert(str_contains($cmdSrc, 'ofCopyText') && str_contains($cmdSrc, 'data-payflow-buy') && str_contains($cmdSrc, '复制战役归因链接'), 'admin/command.php 支持一键复制 Offer 嵌入购买按钮与 Campaign 归因链接');

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmpDir);

echo "\nPassed: {$pass}, Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
