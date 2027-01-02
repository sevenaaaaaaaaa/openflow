<?php
declare(strict_types=1);
/**
 * 芭乐 Pay PayFlow — 原生内嵌交易工作台与插件配置渲染器（P2 统一后台体验）
 *
 * 职责分离：
 *   - 日常经营（mode='business'）：直接内嵌在原生「统一交易中心」（/commerce），涵盖
 *     财务看板 / 四通道订单 / 异常订单中心 / 统一订阅与重试 / 优惠券 / 佣金与提现 / 虚拟货发货；
 *   - 插件管理（mode='config'）：挂载在 /plugin-admin/payflow-commerce，专注上线验收自检、
 *     ¥0.01 沙箱联调与商户密钥配置、SKU 与 Webhook 通道配置。
 */

require_once __DIR__ . '/FamilyBridge.php';
require_once __DIR__ . '/PayFlowCommerce.php';
require_once __DIR__ . '/PayFlowChannels.php';
require_once __DIR__ . '/PayFlowUnifiedSub.php';
require_once __DIR__ . '/PayFlowExceptions.php';
require_once __DIR__ . '/PayFlowFinance.php';
require_once __DIR__ . '/PayFlowReadiness.php';

if (!function_exists('payflow_handle_post')) {

    /**
     * 处理 PayFlow 交易中心与配置页的全部 POST 表单动作
     *
     * @return array{msg:string,type:string,penny_result:?array<string,mixed>,live_intent:?array<string,mixed>}
     */
    function payflow_handle_post(): array {
        $PID = 'payflow-commerce';
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['pf_action'])) {
            return ['msg' => '', 'type' => 'success', 'penny_result' => null, 'live_intent' => null];
        }
        csrf_verify();
        $act = (string)$_POST['pf_action'];
        $msg = '';
        $msgType = 'success';
        $operator = (string)($_SESSION['admin_user'] ?? 'admin');
        $pennyResult = null;
        $liveIntent = null;

        if ($act === 'create_order') {
            $r = pf_order_create([
                'email'        => (string)($_POST['email'] ?? ''),
                'product_slug' => (string)($_POST['product_slug'] ?? ''),
                'amount'       => (float)($_POST['amount'] ?? 0),
                'channel'      => (string)($_POST['channel'] ?? 'manual'),
                'coupon_code'  => (string)($_POST['coupon_code'] ?? ''),
                'ref_code'     => (string)($_POST['ref_code'] ?? ''),
            ]);
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '订单已创建：' . (string)($r['order']['order_no'] ?? '') : ('创建失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'mark_paid') {
            pf_commerce_ensure();
            $no = trim((string)($_POST['order_no'] ?? ''));
            $r = pf_gateway_op($no, 'payment') ? ['ok' => false, 'error' => '线上订单请等待渠道确认'] : pf_order_mark_paid($no);
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已确认收款，自动完成权益激活、虚拟货发货并广播开课/CDP 归因。' : ('确认失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'refund_order') {
            $r = pf_request_refund(trim((string)($_POST['order_no'] ?? '')), 'admin_refund');
            $msgType = !empty($r['ok']) || !empty($r['processing']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已登记退款并回收权益（含关联订阅取消）。人工收款需另行核实资金退回。' : (string)($r['error'] ?? '退款失败');
        } elseif ($act === 'refund_partial') {
            $r = pf_order_refund(
                trim((string)($_POST['order_no'] ?? '')),
                'admin_partial_refund',
                (float)($_POST['refund_amount'] ?? 0),
                trim((string)($_POST['refund_ref'] ?? ''))
            );
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok'])
                ? ('已登记部分退款 ¥' . number_format((float)($r['amount'] ?? 0), 2) . '（累计已退 ¥' . number_format((float)($r['refunded_total'] ?? 0), 2) . '）：权益保留，财务已按实际金额回冲。')
                : ('部分退款失败：' . (string)($r['error'] ?? 'unknown'));
        } elseif ($act === 'gateway_partial_refund') {
            $r = pf_request_partial_refund(
                trim((string)($_POST['order_no'] ?? '')),
                'admin_gateway_partial_refund',
                (float)($_POST['gateway_refund_amount'] ?? 0)
            );
            $msgType = !empty($r['ok']) || !empty($r['processing']) ? 'success' : 'error';
            $msg = !empty($r['ok'])
                ? ('渠道部分退款已确认：¥' . number_format((float)($r['amount'] ?? 0), 2) . '，权益保留，财务已按实际金额回冲。')
                : (!empty($r['processing']) ? (string)$r['error'] : ('渠道部分退款失败：' . (string)($r['error'] ?? 'unknown')));
        } elseif ($act === 'chargeback_order') {
            $r = pf_order_chargeback(
                trim((string)($_POST['order_no'] ?? '')),
                trim((string)($_POST['dispute_reason'] ?? '')),
                trim((string)($_POST['dispute_ref'] ?? ''))
            );
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok'])
                ? '已登记拒付：权益已撤销，财务按剩余金额回冲。'
                : ('拒付登记失败：' . (string)($r['error'] ?? 'unknown'));
        } elseif ($act === 'shipment_transition') {
            require_once __DIR__ . '/OfferCampaignBackbone.php';
            $r = of_physical_shipment_transition(
                trim((string)($_POST['grant_id'] ?? '')),
                trim((string)($_POST['next_status'] ?? '')),
                [
                    'carrier'     => trim((string)($_POST['carrier'] ?? '')),
                    'tracking_no' => trim((string)($_POST['tracking_no'] ?? '')),
                    'note'        => trim((string)($_POST['note'] ?? '')),
                    'operator'    => $operator,
                ]
            );
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok'])
                ? ('实体发货状态已推进至：' . (string)($r['status'] ?? ''))
                : ('发货状态推进失败：' . (string)($r['error'] ?? 'unknown'));
        } elseif ($act === 'save_coupon') {
            $r = pf_coupon_save([
                'code'       => (string)($_POST['code'] ?? ''),
                'kind'       => (string)($_POST['kind'] ?? 'percent'),
                'value'      => (float)($_POST['value'] ?? 10),
                'max_uses'   => (int)($_POST['max_uses'] ?? 100),
                'expires_at' => (string)($_POST['expires_at'] ?? ''),
            ]);
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '优惠券/兑换券已保存。' : ('保存失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'unfreeze_comm') {
            $n = pf_commission_unfreeze();
            $msg = "已批量解冻 {$n} 笔到期佣金。";
        } elseif ($act === 'decide_wd') {
            $r = pf_withdrawal_decide(trim((string)($_POST['wd_id'] ?? '')), trim((string)($_POST['decision'] ?? 'approved')), $operator);
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '提现审批状态已更新。' : ('审批失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'migrate_legacy_subs') {
            $r = pf_sub_migrate_legacy();
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok'])
                ? "旧订阅迁移完成：新增 {$r['migrated']} 条，更新 {$r['updated']} 条，已对齐 {$r['already_synced']} 条。"
                : ('迁移失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'sub_cancel') {
            $r = pf_sub_cancel(trim((string)($_POST['sub_id'] ?? '')), trim((string)($_POST['reason'] ?? 'admin_cancel')), !empty($_POST['immediate']));
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? ('订阅状态已更新为 ' . (string)$r['status']) : ('操作失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'sub_resume') {
            $r = pf_sub_resume(trim((string)($_POST['sub_id'] ?? '')));
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已恢复该订阅为 active。' : ('恢复失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'sub_extend') {
            $r = pf_sub_extend(trim((string)($_POST['sub_id'] ?? '')), max(1, (int)($_POST['months'] ?? 1)));
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已为该订阅人工续期。' : ('续期失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'scan_exceptions') {
            $r = pf_exceptions_scan();
            $msg = "异常扫描完成：检出 {$r['detected']} 项，新开/重开 {$r['opened']} 笔，自动结案 {$r['auto_resolved']} 笔，当前待处理 {$r['open_total']} 笔。";
        } elseif ($act === 'open_exception') {
            $r = pf_exception_open(
                trim((string)($_POST['order_no'] ?? '')),
                'manual_flagged',
                trim((string)($_POST['summary'] ?? '人工发起核账')),
                trim((string)($_POST['severity'] ?? 'medium')),
                $operator
            );
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已登记人工核账工单：' . (string)($r['case']['id'] ?? '') : ('登记失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'exception_act') {
            $r = pf_exception_act(
                trim((string)($_POST['case_id'] ?? '')),
                trim((string)($_POST['exc_action'] ?? 'add_note')),
                $operator,
                [
                    'remote_id' => trim((string)($_POST['remote_id'] ?? '')),
                    'note'      => trim((string)($_POST['note'] ?? '')),
                ]
            );
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? (string)($r['message'] ?? '处理完成') : ('处理失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'run_penny_test') {
            $ch = (string)($_POST['test_channel'] ?? 'alipay_rsa2');
            $em = trim((string)($_POST['test_email'] ?? 'penny-test@nownexts.com')) ?: 'penny-test@nownexts.com';
            $autoRef = !empty($_POST['auto_refund']);
            $pennyResult = pf_run_penny_channel_test($ch, $em, $autoRef);
            $msgType = !empty($pennyResult['ok']) ? 'success' : 'error';
            $msg = !empty($pennyResult['ok'])
                ? "¥0.01 小额通道闭环自测通过（{$ch} · 订单 {$pennyResult['order_no']} · 加密验签与自动发货全通）"
                : ('自测失败：' . (string)($pennyResult['error'] ?? 'unknown'));
        } elseif ($act === 'save_channels') {
            $siteBase = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', 'https://nownexts.com'), '/') : 'https://nownexts.com';
            pf_channels_save([
                'alipay_rsa2' => [
                    'enabled'           => !empty($_POST['alipay_enabled']),
                    'sandbox'           => !empty($_POST['alipay_sandbox']),
                    'app_id'            => trim((string)($_POST['alipay_app_id'] ?? '')),
                    'private_key'       => trim((string)($_POST['alipay_private_key'] ?? '')),
                    'alipay_public_key' => trim((string)($_POST['alipay_public_key'] ?? '')),
                    'notify_url'        => $siteBase . '/api/plugin/payflow-commerce/notify/alipay',
                ],
                'wechat_v3' => [
                    'enabled'       => !empty($_POST['wechat_enabled']),
                    'app_id'        => trim((string)($_POST['wechat_app_id'] ?? '')),
                    'mch_id'        => trim((string)($_POST['wechat_mch_id'] ?? '')),
                    'serial_no'     => trim((string)($_POST['wechat_serial_no'] ?? '')),
                    'api_v3_key'    => trim((string)($_POST['wechat_api_v3_key'] ?? '')),
                    'private_key'   => trim((string)($_POST['wechat_private_key'] ?? '')),
                    'platform_cert' => trim((string)($_POST['wechat_platform_cert'] ?? '')),
                    'notify_url'    => $siteBase . '/api/plugin/payflow-commerce/notify/wechat',
                ],
                'crypto' => [
                    'enabled'       => !empty($_POST['crypto_enabled']),
                    'currency'      => trim((string)($_POST['crypto_currency'] ?? 'USDT-TRC20')),
                    'address'       => trim((string)($_POST['crypto_address'] ?? '')),
                    'rate_cny'      => max(0.01, (float)($_POST['crypto_rate_cny'] ?? 7.20)),
                    'notify_secret' => trim((string)($_POST['crypto_notify_secret'] ?? '')),
                ],
            ]);
            $msg = '商户通道凭据已安全保存至 0600 凭据文件（留空密钥字段自动保留原值）。';
        } elseif ($act === 'create_live_penny') {
            $ch = (string)($_POST['live_channel'] ?? 'alipay_rsa2');
            $em = trim((string)($_POST['live_email'] ?? 'penny-live@nownexts.com')) ?: 'penny-live@nownexts.com';
            $ord = pf_order_create(['email' => $em, 'product_slug' => 'live-penny-' . $ch, 'amount' => 0.01, 'channel' => $ch]);
            if (!empty($ord['ok'])) {
                $chCfg = pf_channels_config();
                $liveIntent = match ($ch) {
                    'alipay_rsa2' => pf_alipay_precreate($ord['order'], $chCfg['alipay_rsa2']),
                    'wechat_v3'   => pf_wechat_native_create($ord['order'], $chCfg['wechat_v3']),
                    'crypto'      => pf_crypto_create_intent($ord['order'], $chCfg['crypto']),
                    default       => ['ok' => true, 'channel' => 'manual', 'order_no' => $ord['order']['order_no'], 'qr_code' => '人工确认单号: ' . $ord['order']['order_no']],
                };
                $msgType = !empty($liveIntent['ok']) ? 'success' : 'error';
                $msg = !empty($liveIntent['ok'])
                    ? '已发起 ¥0.01 真实通道下单，请扫码支付等待自动回调核验。'
                    : ('通道下单返回：' . (string)($liveIntent['error'] ?? '请先在下方填写正式商户私钥'));
            }
        } elseif ($act === 'save_config') {
            $rawMap = trim((string)($_POST['sku_level_map'] ?? ''));
            $parsedMap = [];
            foreach (preg_split('/\R/', $rawMap) ?: [] as $line) {
                $parts = array_map('trim', explode('=', $line, 2));
                if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') $parsedMap[$parts[0]] = $parts[1];
            }
            $cfg = [
                'upstream'                => rtrim(trim((string)($_POST['upstream'] ?? '')), '/'),
                'public_url'              => rtrim(trim((string)($_POST['public_url'] ?? '')), '/'),
                'api_key'                 => trim((string)($_POST['api_key'] ?? '')),
                'webhook_secret'          => trim((string)($_POST['webhook_secret'] ?? '')),
                'native_checkout_enabled' => !empty($_POST['native_checkout_enabled']),
                'inject_checkout_js'      => !empty($_POST['inject_checkout_js']),
                'sku_level_map'           => $parsedMap,
            ];
            FamilyBridge::saveConfig($PID, $cfg);
            $msg = 'PayFlow 商业收款配置已保存。';
        }

        if (function_exists('admin_workspace_prg')) {
            $extra = [];
            if (is_array($pennyResult)) $extra['penny_result'] = $pennyResult;
            if (is_array($liveIntent)) $extra['live_intent'] = $liveIntent;
            admin_workspace_prg($msgType, $msg, $extra);
        }

        return ['msg' => $msg, 'type' => $msgType, 'penny_result' => $pennyResult, 'live_intent' => $liveIntent];
    }

    /**
     * 渲染 PayFlow 原生工作台或插件配置与诊断视图
     *
     * @param array{
     *   base_url?:string,
     *   tab_param?:string,
     *   tab?:string,
     *   mode?:string,
     *   embedded?:bool,
     *   render_tabs?:bool,
     *   render_kpis?:bool,
     *   post_result?:?array<string,mixed>
     * } $opts
     */
    function payflow_render_workspace(array $opts = []): void {
        $PID = 'payflow-commerce';
        $baseUrl = (string)($opts['base_url'] ?? '/commerce');
        $tabParam = (string)($opts['tab_param'] ?? 'tab');
        $mode = (string)($opts['mode'] ?? 'business'); // business | config | all
        $embedded = (bool)($opts['embedded'] ?? true);
        $renderTabs = array_key_exists('render_tabs', $opts) ? (bool)$opts['render_tabs'] : !$embedded;
        $renderKpis = array_key_exists('render_kpis', $opts) ? (bool)$opts['render_kpis'] : !$embedded;

        $postRes = is_array($opts['post_result'] ?? null) ? $opts['post_result'] : payflow_handle_post();
        $msg = (string)($postRes['msg'] ?? '');
        $msgType = (string)($postRes['type'] ?? 'success');
        $pennyResult = $postRes['penny_result'] ?? (function_exists('flash_extra') ? flash_extra('penny_result') : null);
        $liveIntent = $postRes['live_intent'] ?? (function_exists('flash_extra') ? flash_extra('live_intent') : null);

        $mkUrl = static function (array $params = []) use ($baseUrl): string {
            $q = array_filter($params, static fn($v) => $v !== '' && $v !== null);
            if (!$q) return $baseUrl;
            $sep = str_contains($baseUrl, '?') ? '&' : '?';
            return $baseUrl . $sep . http_build_query($q);
        };

        $businessTabs = ['finance', 'orders', 'exceptions', 'subscriptions', 'coupons', 'commissions', 'deliveries'];
        $configTabs = ['readiness', 'sandbox', 'config'];
        $allTabs = array_merge($businessTabs, $configTabs);

        $defaultTab = $mode === 'config' ? 'readiness' : 'finance';
        $requested = isset($opts['tab']) ? (string)$opts['tab'] : (string)($_GET[$tabParam] ?? $defaultTab);
        $tab = in_array($requested, $allTabs, true) ? $requested : $defaultTab;

        pf_commerce_ensure();
        $cfg = FamilyBridge::config($PID);
        $rev = pf_revenue_summary();
        $excSum = pf_exceptions_summary();
        $excOpenCount = (int)($excSum['open'] ?? 0) + (int)($excSum['investigating'] ?? 0);

        $gwPending = [];
        if ($tab === 'orders') {
            foreach (Database::query("SELECT * FROM pf_gateway_refunds WHERE state IN ('processing','review')") as $gr) {
                $gwPending[(string)$gr['order_no']][] = $gr;
            }
        }
        $orders = $tab === 'orders' ? Database::query("SELECT o.*, p.state AS payment_state, r.state AS refund_state FROM pf_orders o
            LEFT JOIN pf_gateway_ops p ON o.order_no=p.order_no AND p.kind='payment'
            LEFT JOIN pf_gateway_ops r ON o.order_no=r.order_no AND r.kind='refund' ORDER BY o.created_at DESC LIMIT 100") : [];
        $subs = $tab === 'subscriptions' ? pf_sub_unified_list(['limit' => 150]) : [];
        $subDrift = $tab === 'subscriptions' ? pf_sub_legacy_drift() : null;
        $finDays = isset($_GET['days']) ? max(0, (int)$_GET['days']) : 30;
        $finance = $tab === 'finance' ? pf_finance_dashboard(['days' => $finDays]) : null;
        $excFilterStatus = (string)($_GET['exc_status'] ?? 'active');
        $excCases = $tab === 'exceptions' ? pf_exceptions_list(['status' => $excFilterStatus, 'limit' => 100]) : [];
        $readiness = $tab === 'readiness' ? pf_readiness_check(['scan_exceptions' => false]) : null;
        $coupons = $tab === 'coupons' ? Database::query("SELECT * FROM pf_coupons ORDER BY created_at DESC LIMIT 100") : [];
        $comms = $tab === 'commissions' ? Database::query("SELECT * FROM pf_commissions ORDER BY created_at DESC LIMIT 100") : [];
        $wds = $tab === 'commissions' ? Database::query("SELECT * FROM pf_withdrawals ORDER BY created_at DESC LIMIT 50") : [];
        $deliveries = $tab === 'deliveries' ? Database::query("SELECT * FROM pf_deliveries ORDER BY created_at DESC LIMIT 100") : [];
        $physicalShipments = [];
        if ($tab === 'deliveries' && is_file(__DIR__ . '/OfferCampaignBackbone.php')) {
            require_once __DIR__ . '/OfferCampaignBackbone.php';
            if (function_exists('of_physical_shipments_list')) {
                $physicalShipments = of_physical_shipments_list('', 100);
            }
        }
        $mapLines = [];
        foreach ((array)($cfg['sku_level_map'] ?? []) as $k => $v) $mapLines[] = $k . '=' . $v;
        ?>
        <?php if (!$embedded): ?>
        <div class="of-flow-head" data-provider="payflow-commerce">
          <div>
            <h1>芭乐 Pay PayFlow · <?=$mode === 'config' ? '通道配置与上线诊断' : '原生收款与商业收口中心'?></h1>
            <p class="sub"><?=$mode === 'config'
                ? '插件页专责商户通道密钥、¥0.01 沙箱验签联调、SKU/Webhook 配置与上线验收自检；日常订单、订阅、财务与核账请直接在「统一交易中心」处理。'
                : '四通道收款 · 统一订阅与 1/3/5 天重试 · 异常核账补偿 · 财务看板与虚拟货自动发货。'?></p>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <a class="btn btn-primary btn-sm" href="/commerce">打开统一交易中心 →</a>
            <a class="btn btn-ghost btn-sm" href="/partner" target="_blank">/partner 业绩页 ↗</a>
          </div>
        </div>
        <?php endif; ?>

        <?php if ($msg): ?><?=msg($msgType, $msg)?><?php endif; ?>

        <?php if ($renderKpis): ?>
        <div class="of-flow-kpis">
          <div class="of-flow-kpi"><div class="k-l">成交订单 / 总额</div><div class="k-v"><?=$rev['paid_orders']?> <span class="k-s">· ¥<?=number_format($rev['gross_revenue'], 2)?></span></div></div>
          <div class="of-flow-kpi"><div class="k-l">有效付费权益</div><div class="k-v"><?=$rev['active_entitlements']?></div></div>
          <div class="of-flow-kpi"><div class="k-l">待处理异常单</div><div class="k-v" style="<?=$excOpenCount > 0 ? 'color:var(--danger)' : ''?>"><?=$excOpenCount?> <span class="k-s">· 高危 <?=(int)$excSum['critical_open'] + (int)$excSum['high_open']?></span></div></div>
          <div class="of-flow-kpi"><div class="k-l">待审提现 / 退款</div><div class="k-v"><?=$rev['pending_withdrawals']?> <span class="k-s">· 退 <?=$rev['refunded_orders']?> 笔</span></div></div>
        </div>
        <?php endif; ?>

        <?php if ($renderTabs): ?>
        <nav class="of-flow-tabs" data-provider="payflow-commerce">
          <?php if ($mode === 'config'): ?>
            <a class="of-flow-tab <?=$tab === 'readiness' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'readiness']))?>">上线验收自检</a>
            <a class="of-flow-tab <?=$tab === 'sandbox' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'sandbox']))?>">¥0.01 联调与商户密钥</a>
            <a class="of-flow-tab <?=$tab === 'config' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'config']))?>">SKU 与 Webhook 配置</a>
          <?php else: ?>
            <a class="of-flow-tab <?=$tab === 'finance' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'finance']))?>">财务看板</a>
            <a class="of-flow-tab <?=$tab === 'orders' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'orders']))?>">四通道订单</a>
            <a class="of-flow-tab <?=$tab === 'exceptions' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'exceptions']))?>">异常订单中心<?=$excOpenCount > 0 ? " ({$excOpenCount})" : ''?></a>
            <a class="of-flow-tab <?=$tab === 'subscriptions' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'subscriptions']))?>">统一订阅与重试</a>
            <a class="of-flow-tab <?=$tab === 'coupons' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'coupons']))?>">优惠券与兑换券</a>
            <a class="of-flow-tab <?=$tab === 'commissions' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'commissions']))?>">佣金与提现 (<?=$rev['pending_withdrawals']?>)</a>
            <a class="of-flow-tab <?=$tab === 'deliveries' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'deliveries']))?>">虚拟货发货</a>
            <?php if ($mode === 'all'): ?>
              <a class="of-flow-tab <?=$tab === 'readiness' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'readiness']))?>">上线验收自检</a>
              <a class="of-flow-tab <?=$tab === 'sandbox' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'sandbox']))?>">¥0.01 联调与密钥</a>
              <a class="of-flow-tab <?=$tab === 'config' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'config']))?>">SKU 与 Webhook</a>
            <?php endif; ?>
          <?php endif; ?>
        </nav>
        <?php endif; ?>

        <?php if ($tab === 'finance' && is_array($finance)):
          $fr = $finance['revenue']; $fs = $finance['subscriptions']; $fc = $finance['commissions'];
        ?>
          <div class="card mb-4">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
              <div>
                <h2 style="margin:0">统一财务看板（收入 · 退款 · 续费 · 佣金）</h2>
                <p class="sub" style="margin:4px 0 0">窗口：<?=$finDays > 0 ? "近 {$finDays} 天（{$finance['window']['from']} ~ {$finance['window']['to']}）" : '全部历史'?> · 已自动去重 <?=(int)$fr['deduped_legacy']?> 条旧商城镜像单，避免重复记账。</p>
              </div>
              <div style="display:flex;gap:6px;flex-wrap:wrap">
                <?php foreach ([7 => '7天', 30 => '30天', 90 => '90天', 0 => '全部'] as $dk => $dl): ?>
                  <a class="btn <?=$finDays === $dk ? 'btn-primary' : 'btn-ghost'?> btn-sm" href="<?=htmlspecialchars($mkUrl([$tabParam => 'finance', 'days' => (string)$dk]))?>"><?=$dl?></a>
                <?php endforeach; ?>
                <a class="btn btn-ghost btn-sm" href="/api/plugin/<?=$PID?>/finance-csv?days=<?=$finDays?>">⬇ 导出 CSV 对账单</a>
              </div>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin-top:14px">
              <div class="of-flow-kpi"><div class="k-l">总收款（<?=$fr['collected_orders']?> 笔）</div><div class="k-v">¥<?=number_format((float)$fr['gross_collected'], 2)?></div><div class="k-s">客单 ¥<?=number_format((float)$fr['avg_order_value'], 2)?> · 优惠 ¥<?=number_format((float)$fr['discount_total'], 2)?></div></div>
              <div class="of-flow-kpi"><div class="k-l">退款总额（<?=$fr['refunded_orders']?> 笔）</div><div class="k-v" style="color:var(--danger)">¥<?=number_format((float)$fr['refunded_amount'], 2)?></div><div class="k-s">退款率 <?=$fr['refund_rate']?>%</div></div>
              <div class="of-flow-kpi"><div class="k-l">净收入 / 扣佣留存</div><div class="k-v" style="color:var(--ok)">¥<?=number_format((float)$fr['net_revenue'], 2)?></div><div class="k-s">扣佣留存 ¥<?=number_format((float)$finance['net_retained_revenue'], 2)?></div></div>
              <div class="of-flow-kpi"><div class="k-l">订阅 MRR / ARR</div><div class="k-v">¥<?=number_format((float)$fs['mrr'], 2)?></div><div class="k-s">ARR ¥<?=number_format((float)$fs['arr'], 0)?> · 风险 ¥<?=number_format((float)$fs['at_risk_mrr'], 2)?></div></div>
              <div class="of-flow-kpi"><div class="k-l">当期续费净额</div><div class="k-v">¥<?=number_format((float)$fr['renewal_net'], 2)?></div><div class="k-s"><?=$fr['renewal_orders']?> 笔续费 · 代扣签约 <?=$fs['mandate_active']?></div></div>
              <div class="of-flow-kpi"><div class="k-l">未结佣金负债</div><div class="k-v">¥<?=number_format((float)$fc['unpaid_liability'], 2)?></div><div class="k-s">冻结 ¥<?=number_format((float)$fc['frozen'], 2)?> · 可提 ¥<?=number_format((float)$fc['available'], 2)?> · 回扣 ¥<?=number_format((float)$fc['clawed_back_total'], 2)?></div></div>
            </div>
          </div>

          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:14px;margin-bottom:14px">
            <div class="card">
              <h2>按支付通道拆解</h2>
              <?php if (empty($finance['by_channel'])): ?><p class="muted">窗口内暂无成交记录</p><?php else: ?>
              <table>
                <thead><tr><th>通道</th><th>已付/退款</th><th>总收款</th><th>退款</th><th>净额</th><th>占比</th></tr></thead>
                <tbody>
                  <?php foreach ($finance['by_channel'] as $bc): ?>
                  <tr>
                    <td><code><?=htmlspecialchars((string)$bc['channel'])?></code></td>
                    <td><?=(int)$bc['paid_orders']?> / <?=(int)$bc['refunded_orders']?></td>
                    <td>¥<?=number_format((float)$bc['gross'], 2)?></td>
                    <td>¥<?=number_format((float)$bc['refunded'], 2)?></td>
                    <td><strong>¥<?=number_format((float)$bc['net'], 2)?></strong></td>
                    <td><?=$bc['share_pct']?>%</td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
              <?php endif; ?>
            </div>
            <div class="card">
              <h2>订阅健康与伙伴佣金 Top</h2>
              <p class="sub">活跃 <?=$fs['active']?> · 重试中 <?=$fs['past_due']?> · 宽限期 <?=$fs['grace']?> · 待取消 <?=$fs['pending_cancel']?> · 7日内到期 <?=$fs['expiring_7d']?> · 已退/降级 <?=$fs['downgraded'] + $fs['expired'] + $fs['cancelled']?></p>
              <?php if (empty($finance['top_partners'])): ?><p class="muted">暂无分销伙伴佣金记录</p><?php else: ?>
              <table>
                <thead><tr><th>伙伴码</th><th>单数</th><th>GMV</th><th>冻结/可提</th><th>已打款</th><th>回扣</th></tr></thead>
                <tbody>
                  <?php foreach (array_slice($finance['top_partners'], 0, 8) as $tp): ?>
                  <tr>
                    <td><code><?=htmlspecialchars((string)$tp['partner_code'])?></code></td>
                    <td><?=(int)$tp['orders']?></td>
                    <td>¥<?=number_format((float)$tp['gmv'], 2)?></td>
                    <td>¥<?=number_format((float)$tp['frozen'], 2)?> / ¥<?=number_format((float)$tp['available'], 2)?></td>
                    <td>¥<?=number_format((float)$tp['withdrawn'], 2)?></td>
                    <td>¥<?=number_format((float)$tp['clawed_back'], 2)?></td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
              <?php endif; ?>
            </div>
          </div>

          <div class="card">
            <h2>每日财务流水趋势（<?=count($finance['daily_series'])?> 天）</h2>
            <?php if (empty($finance['daily_series'])): ?><p class="muted">窗口内暂无日流水数据</p><?php else: ?>
            <table>
              <thead><tr><th>日期</th><th>订单数</th><th>总收款</th><th>其中续费</th><th>退款</th><th>有效佣金</th><th>当日净额</th></tr></thead>
              <tbody>
                <?php foreach (array_reverse($finance['daily_series']) as $ds): ?>
                <tr>
                  <td><code><?=htmlspecialchars((string)$ds['day'])?></code></td>
                  <td><?=(int)$ds['orders']?></td>
                  <td>¥<?=number_format((float)$ds['gross'], 2)?></td>
                  <td>¥<?=number_format((float)$ds['renewal'], 2)?></td>
                  <td>¥<?=number_format((float)$ds['refunded'], 2)?></td>
                  <td>¥<?=number_format((float)$ds['commission'], 2)?></td>
                  <td><strong>¥<?=number_format((float)$ds['net'], 2)?></strong></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
            <?php endif; ?>
          </div>
        <?php elseif ($tab === 'exceptions'): ?>
          <div class="card mb-4">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
              <div>
                <h2 style="margin:0">支付异常订单中心（核账 · 安全补偿 · 审计追踪）</h2>
                <p class="sub" style="margin:4px 0 0">集中管理退款异常、支付超时、已付未发货缺口、商城投影漂移与人工争议单；人工核账入账/确认退款均须填写渠道流水号并落盘审计日志。</p>
              </div>
              <div style="display:flex;gap:8px;flex-wrap:wrap">
                <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'exceptions']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="scan_exceptions"><button class="btn btn-primary btn-sm">🔍 立即扫描异常</button></form>
                <?php foreach (['active' => '待处理', 'resolved' => '已结案', 'ignored' => '已忽略', '' => '全部'] as $sk => $sl): ?>
                  <a class="btn <?=$excFilterStatus === $sk ? 'btn-primary' : 'btn-ghost'?> btn-sm" href="<?=htmlspecialchars($mkUrl([$tabParam => 'exceptions', 'exc_status' => $sk]))?>"><?=$sl?></a>
                <?php endforeach; ?>
              </div>
            </div>
            <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'exceptions']))?>" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;align-items:center">
              <?=csrf_field()?>
              <input type="hidden" name="pf_action" value="open_exception">
              <input name="order_no" placeholder="订单号（手动登记核账单）" required style="min-width:190px">
              <select name="severity"><option value="medium">普通</option><option value="high">高危</option><option value="critical">严重</option></select>
              <input name="summary" placeholder="异常说明（如：用户反馈扣款未到账，待查商户流水）" required style="flex:1;min-width:220px">
              <button class="btn btn-ghost btn-sm">+ 登记人工核账单</button>
            </form>
          </div>

          <div class="card">
            <h2>异常工单列表（<?=count($excCases)?>）</h2>
            <?php if (empty($excCases)): ?>
              <?=empty_state('当前筛选下没有异常订单', '点击上方「立即扫描异常」巡检退款卡单、支付超时、发货缺口与商城投影一致性。')?>
            <?php else: ?>
              <?php foreach ($excCases as $ec): ?>
              <div style="border:1px solid var(--border);border-radius:12px;padding:14px;margin-bottom:12px">
                <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center">
                  <div>
                    <span class="badge <?=$ec['severity'] === 'critical' ? 'badge-red' : ($ec['severity'] === 'high' ? 'badge-yellow' : 'badge-gray')?>"><?=htmlspecialchars((string)$ec['severity'])?></span>
                    <strong><?=htmlspecialchars((string)$ec['kind_label'])?></strong>
                    · 单号 <code><?=htmlspecialchars((string)$ec['order_no'])?></code>
                    <?php if (!empty($ec['amount'])): ?>· ¥<?=number_format((float)$ec['amount'], 2)?> (<?=htmlspecialchars((string)($ec['channel'] ?? ''))?>)<?php endif; ?>
                    <?php if (!empty($ec['email'])): ?>· <?=htmlspecialchars((string)$ec['email'])?><?php endif; ?>
                  </div>
                  <div class="text-sm text-muted">
                    工单 <code><?=htmlspecialchars((string)$ec['id'])?></code> · 状态 <strong><?=htmlspecialchars((string)$ec['status'])?></strong> · 订单态 <?=htmlspecialchars((string)($ec['order_status'] ?? '—'))?>
                  </div>
                </div>
                <p style="margin:8px 0;font-size:13px"><?=htmlspecialchars((string)$ec['summary'])?></p>
                <?php if (!empty($ec['resolution'])): ?>
                  <p class="text-sm" style="color:var(--ok);margin:0 0 8px">结案说明：<?=htmlspecialchars((string)$ec['resolution'])?>（<?=htmlspecialchars((string)$ec['resolved_by'])?> · <?=htmlspecialchars(substr((string)$ec['resolved_at'], 0, 19))?>）</p>
                <?php endif; ?>

                <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:8px">
                  <?php if (in_array($ec['status'], ['open', 'investigating'], true)): ?>
                    <?php if ($ec['kind'] === 'delivery_missing'): ?>
                      <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'exceptions']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="exception_act"><input type="hidden" name="case_id" value="<?=htmlspecialchars((string)$ec['id'])?>"><input type="hidden" name="exc_action" value="repair_delivery"><button class="btn btn-primary btn-sm">一键补发 License/发票</button></form>
                    <?php endif; ?>
                    <?php if ($ec['kind'] === 'cart_mismatch'): ?>
                      <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'exceptions']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="exception_act"><input type="hidden" name="case_id" value="<?=htmlspecialchars((string)$ec['id'])?>"><input type="hidden" name="exc_action" value="sync_cart"><button class="btn btn-primary btn-sm">对齐商城投影</button></form>
                    <?php endif; ?>
                    <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'exceptions']))?>" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                      <?=csrf_field()?>
                      <input type="hidden" name="pf_action" value="exception_act">
                      <input type="hidden" name="case_id" value="<?=htmlspecialchars((string)$ec['id'])?>">
                      <select name="exc_action">
                        <option value="add_note">记录核账备注</option>
                        <?php if (($ec['order_status'] ?? '') === 'pending'): ?><option value="manual_confirm_paid">人工核账确认入账（需流水号）</option><?php endif; ?>
                        <?php if (($ec['order_status'] ?? '') === 'paid'): ?><option value="manual_confirm_refund">人工核账确认退款（需退款号）</option><?php endif; ?>
                        <option value="resolve">标记已解决</option>
                        <option value="ignore">忽略误报</option>
                      </select>
                      <input name="remote_id" placeholder="渠道交易/退款流水号（核账必填）" value="<?=htmlspecialchars((string)$ec['remote_id'])?>" style="width:200px">
                      <input name="note" placeholder="核账/补偿说明" style="width:220px">
                      <button class="btn btn-ghost btn-sm">执行</button>
                    </form>
                  <?php else: ?>
                    <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'exceptions']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="exception_act"><input type="hidden" name="case_id" value="<?=htmlspecialchars((string)$ec['id'])?>"><input type="hidden" name="exc_action" value="reopen"><button class="btn btn-ghost btn-sm">重新打开</button></form>
                  <?php endif; ?>
                </div>

                <?php if (!empty($ec['logs'])): ?>
                <details style="margin-top:8px;font-size:12px">
                  <summary style="cursor:pointer;color:var(--muted)">查看追踪时间线（<?=count($ec['logs'])?> 条）</summary>
                  <ul style="margin:6px 0 0 18px;padding:0;line-height:1.7">
                    <?php foreach ($ec['logs'] as $lg): ?>
                      <li><code><?=htmlspecialchars(substr((string)$lg['created_at'], 0, 19))?></code> [<?=htmlspecialchars((string)$lg['operator'])?> · <?=htmlspecialchars((string)$lg['action'])?>] <?=htmlspecialchars((string)$lg['note'])?></li>
                    <?php endforeach; ?>
                  </ul>
                </details>
                <?php endif; ?>
              </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        <?php elseif ($tab === 'readiness' && is_array($readiness)):
          $rc = $readiness['counts'];
          $gradeBadge = $readiness['grade'] === 'go' ? 'badge-green' : ($readiness['grade'] === 'caution' ? 'badge-yellow' : 'badge-red');
          $gradeLabel = $readiness['grade'] === 'go' ? 'GO · 全项通过' : ($readiness['grade'] === 'caution' ? 'CAUTION · 无阻断但有提示' : 'BLOCKED · 存在阻断项');
        ?>
          <div class="card mb-4">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
              <div>
                <h2 style="margin:0">商户配置检查与上线验收 <span class="badge <?=$gradeBadge?>"><?=$gradeLabel?></span></h2>
                <p class="sub" style="margin:4px 0 0">只读与内存加密原语自检（绝不发起真实扣款/退款，不改动生产环境）；CLI 命令：<code>php scripts/payflow-readiness.php --strict</code></p>
              </div>
              <div class="text-sm">PASS <strong><?=(int)$rc['pass']?></strong> · WARN <strong><?=(int)$rc['warn']?></strong> · FAIL <strong style="color:var(--danger)"><?=(int)$rc['fail']?></strong></div>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;margin-top:12px">
              <?php foreach ($readiness['channels_summary'] as $cs): ?>
              <div style="padding:10px 12px;border:1px solid var(--border);border-radius:10px;font-size:13px">
                <div style="display:flex;justify-content:space-between;align-items:center">
                  <strong><?=htmlspecialchars((string)$cs['label'])?></strong>
                  <span class="badge <?=$cs['status'] === 'pass' ? 'badge-green' : ($cs['status'] === 'fail' ? 'badge-red' : 'badge-yellow')?>"><?=$cs['online_ready'] ? '生产就绪' : ($cs['enabled'] ? '待完善' : '未启用')?></span>
                </div>
                <?php if (!empty($cs['issues'])): ?><div style="color:var(--danger);font-size:12px;margin-top:4px"><?=htmlspecialchars(implode('；', $cs['issues']))?></div><?php endif; ?>
                <?php if (!empty($cs['warnings'])): ?><div style="color:var(--warn);font-size:12px;margin-top:4px"><?=htmlspecialchars(implode('；', $cs['warnings']))?></div><?php endif; ?>
              </div>
              <?php endforeach; ?>
            </div>
          </div>

          <div class="card mb-4">
            <h2>逐项验收清单（<?=count($readiness['checks'])?> 项）</h2>
            <table>
              <thead><tr><th>状态</th><th>分组</th><th>检查项</th><th>结果说明</th><th>修复指引</th></tr></thead>
              <tbody>
                <?php foreach ($readiness['checks'] as $ck): ?>
                <tr>
                  <td><span class="badge <?=$ck['status'] === 'pass' ? 'badge-green' : ($ck['status'] === 'fail' ? 'badge-red' : 'badge-yellow')?>"><?=strtoupper((string)$ck['status'])?></span></td>
                  <td class="text-sm text-muted"><?=htmlspecialchars((string)$ck['group'])?></td>
                  <td><strong><?=htmlspecialchars((string)$ck['label'])?></strong></td>
                  <td class="text-sm"><?=htmlspecialchars((string)$ck['detail'])?></td>
                  <td class="text-sm text-muted"><?=htmlspecialchars((string)($ck['remediation'] ?: '—'))?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <div class="card">
            <h2>上线前人工确认清单</h2>
            <ul style="margin:0 0 0 18px;line-height:1.8;font-size:13px">
              <?php foreach ($readiness['next_actions'] as $na): ?>
                <li><strong>[<?=htmlspecialchars((string)$na['priority'])?>] <?=htmlspecialchars((string)$na['label'])?>：</strong><?=htmlspecialchars((string)$na['action'])?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php elseif ($tab === 'orders'): ?>
          <div class="card mb-4">
            <h2>快速建单（四通道 + 优惠券 + 推荐归因）</h2>
            <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'orders']))?>" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:8px;align-items:end">
              <?=csrf_field()?>
              <input type="hidden" name="pf_action" value="create_order">
              <input type="email" name="email" placeholder="买家邮箱" required>
              <input name="product_slug" placeholder="商品/课程 SKU" required>
              <input type="number" step="0.01" name="amount" placeholder="金额" value="299" required>
              <select name="channel"><?php foreach (PF_PAYMENT_CHANNELS as $ck => $cv): ?><option value="<?=htmlspecialchars($ck)?>"><?=htmlspecialchars($cv['label'])?></option><?php endforeach; ?></select>
              <input name="coupon_code" placeholder="优惠券/兑换券（可选）">
              <input name="ref_code" placeholder="推荐码（可选）">
              <button class="btn btn-primary btn-sm">+ 创建订单</button>
            </form>
          </div>
          <div class="card">
            <h2>订单台账（<?=count($orders)?>）</h2>
            <?php if (!$orders): ?>
              <?=empty_state('暂无订单', '在上方创建一笔收款单，或通过四通道收银台接入真实付款。', '查看财务看板', $mkUrl([$tabParam => 'finance']))?>
            <?php else: ?>
              <table>
                <thead><tr><th>订单号</th><th>买家</th><th>SKU</th><th>金额 / 通道</th><th>状态</th><th>操作</th></tr></thead>
                <tbody>
                  <?php foreach ($orders as $o): ?>
                  <tr>
                    <td><code><?=htmlspecialchars((string)$o['order_no'])?></code></td>
                    <td><?=htmlspecialchars((string)$o['email'])?></td>
                    <td><code><?=htmlspecialchars((string)$o['product_slug'])?></code></td>
                    <td>¥<?=number_format((float)$o['amount'], 2)?> · <?=htmlspecialchars((string)$o['channel'])?><?php if ((float)($o['refund_amount'] ?? 0) > 0): ?> <span class="muted">· 已退 ¥<?=number_format((float)$o['refund_amount'], 2)?></span><?php endif; ?><?php if (!empty($gwPending[(string)$o['order_no']])): ?> <span class="muted">· 渠道退款处理中 <?=count($gwPending[(string)$o['order_no']])?> 笔</span><?php endif; ?></td>
                    <td><strong><?=htmlspecialchars((string)$o['status'])?></strong></td>
                    <td>
                      <?php if ($o['refund_state'] === 'review'): ?>
                        <a class="btn btn-ghost btn-sm" style="color:var(--danger)" href="<?=htmlspecialchars($mkUrl([$tabParam => 'exceptions']))?>">退款异常，去核账 →</a>
                      <?php elseif ($o['refund_state'] === 'processing'): ?>
                        <span class="muted">退款处理中</span>
                      <?php elseif ($o['payment_state'] === 'pending'): ?>
                        <span class="muted">等待渠道确认</span>
                      <?php elseif ($o['status'] === 'pending'): ?>
                        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'orders']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="mark_paid"><input type="hidden" name="order_no" value="<?=htmlspecialchars((string)$o['order_no'])?>"><button class="btn btn-primary btn-sm">确认收款并自动发货</button></form>
                      <?php elseif ($o['status'] === 'paid'): ?>
                        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'orders']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="refund_order"><input type="hidden" name="order_no" value="<?=htmlspecialchars((string)$o['order_no'])?>"><button class="btn btn-ghost btn-sm">全额退款撤权</button></form>
                        <details style="display:inline-block;margin-left:6px;vertical-align:top">
                          <summary class="btn btn-ghost btn-sm">部分退款 / 拒付</summary>
                          <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'orders']))?>" style="margin-top:6px;display:grid;gap:6px;min-width:240px">
                            <?=csrf_field()?>
                            <input type="hidden" name="order_no" value="<?=htmlspecialchars((string)$o['order_no'])?>">
                            <input class="inp" type="number" step="0.01" min="0.01" name="refund_amount" placeholder="部分退款金额（留空=全额）">
                            <input class="inp" type="text" name="refund_ref" placeholder="渠道退款凭证号（渠道订单必填）">
                            <button class="btn btn-ghost btn-sm" name="pf_action" value="refund_partial">登记部分退款</button>
                            <?php if (in_array((string)$o['channel'], ['alipay_rsa2', 'wechat_v3'], true)): ?>
                              <input class="inp" type="number" step="0.01" min="0.01" name="gateway_refund_amount" placeholder="向渠道发起部分退款金额">
                              <button class="btn btn-ghost btn-sm" name="pf_action" value="gateway_partial_refund">向渠道发起部分退款</button>
                            <?php endif; ?>
                            <input class="inp" type="text" name="dispute_reason" placeholder="拒付原因">
                            <input class="inp" type="text" name="dispute_ref" placeholder="渠道争议/拒付编号（渠道订单必填）">
                            <button class="btn btn-ghost btn-sm" name="pf_action" value="chargeback_order">登记拒付（撤权 + 回冲）</button>
                          </form>
                        </details>
                      <?php else: ?>
                        <span class="muted">—</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        <?php elseif ($tab === 'subscriptions'): ?>
          <div class="card mb-4" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
            <div>
              <h2 style="margin:0">统一订阅队列（SQLite 单轨真源 · <?=count($subs)?>）</h2>
              <p class="sub" style="margin:4px 0 0">旧订阅 state.json 与 PayFlow 订阅已统一收编；历史未迁移 <?=(int)($subDrift['unmigrated'] ?? 0)?> 条 / 状态漂移 <?=(int)($subDrift['drifted'] ?? 0)?> 条。</p>
            </div>
            <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'subscriptions']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="migrate_legacy_subs"><button class="btn btn-primary btn-sm">一键迁移对齐旧订阅</button></form>
          </div>
          <div class="card">
            <?php if (!$subs): ?>
              <?=empty_state('暂无订阅记录', '创建周期订阅或迁移历史订阅后，系统到期自动处理续费、1/3/5 天重试与宽限期降级。', '返回订单页', $mkUrl([$tabParam => 'orders']))?>
            <?php else: ?>
              <table>
                <thead><tr><th>订阅 ID / 来源</th><th>邮箱 / 会员</th><th>计划 / 金额</th><th>通道与代扣</th><th>状态 / 重试</th><th>到期时间</th><th>操作</th></tr></thead>
                <tbody>
                  <?php foreach ($subs as $s): ?>
                  <tr>
                    <td><code><?=htmlspecialchars((string)$s['id'])?></code><div class="text-sm text-muted"><?=htmlspecialchars((string)($s['source'] ?? 'payflow'))?></div></td>
                    <td><?=htmlspecialchars((string)$s['email'])?><?=!empty($s['member_id']) ? '<div class="text-sm text-muted">' . htmlspecialchars((string)$s['member_id']) . '</div>' : ''?></td>
                    <td><code><?=htmlspecialchars((string)$s['product_slug'])?></code> · ¥<?=number_format((float)$s['amount'], 2)?>/<?=(int)$s['plan_days']?>天</td>
                    <td class="text-sm"><?=htmlspecialchars((string)$s['channel'])?><?=!empty($s['mandate_state']) ? ' · 代扣:' . htmlspecialchars((string)$s['mandate_state']) : ''?></td>
                    <td><strong><?=htmlspecialchars((string)$s['status'])?></strong><div class="text-sm text-muted">重试 <?=(int)$s['retry_count']?> 次 <?=htmlspecialchars(substr((string)$s['next_retry_at'], 0, 16))?></div></td>
                    <td><?=htmlspecialchars(substr((string)$s['current_period_end'], 0, 19))?></td>
                    <td style="white-space:nowrap">
                      <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'subscriptions']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="sub_extend"><input type="hidden" name="sub_id" value="<?=htmlspecialchars((string)$s['id'])?>"><input type="hidden" name="months" value="1"><button class="btn btn-ghost btn-sm">+1月</button></form>
                      <?php if (in_array($s['status'], ['active', 'past_due', 'grace'], true)): ?>
                        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'subscriptions']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="sub_cancel"><input type="hidden" name="sub_id" value="<?=htmlspecialchars((string)$s['id'])?>"><button class="btn btn-ghost btn-sm">到期取消</button></form>
                      <?php elseif ($s['status'] === 'pending_cancel'): ?>
                        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'subscriptions']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="sub_resume"><input type="hidden" name="sub_id" value="<?=htmlspecialchars((string)$s['id'])?>"><button class="btn btn-primary btn-sm">恢复</button></form>
                      <?php endif; ?>
                    </td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        <?php elseif ($tab === 'coupons'): ?>
          <div class="card mb-4">
            <h2>新建优惠券 / 一次性兑换券</h2>
            <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'coupons']))?>" style="display:flex;gap:8px;flex-wrap:wrap">
              <?=csrf_field()?>
              <input type="hidden" name="pf_action" value="save_coupon">
              <input name="code" placeholder="券码（如 VIP80 / FREE2026）" required>
              <select name="kind"><option value="percent">百分比折扣 (%)</option><option value="fixed">立减金额 (¥)</option><option value="redeem">100% 兑换券</option></select>
              <input type="number" step="0.01" name="value" value="20" placeholder="面值">
              <input type="number" name="max_uses" value="100" placeholder="上限次数">
              <button class="btn btn-primary btn-sm">保存券码</button>
            </form>
          </div>
          <div class="card">
            <h2>券码列表（<?=count($coupons)?>）</h2>
            <table>
              <thead><tr><th>券码</th><th>类型</th><th>面值</th><th>已用 / 上限</th><th>状态</th></tr></thead>
              <tbody>
                <?php foreach ($coupons as $cp): ?>
                <tr><td><code><?=htmlspecialchars((string)$cp['code'])?></code></td><td><?=htmlspecialchars((string)$cp['kind'])?></td><td><?=(float)$cp['value']?></td><td><?=(int)$cp['used_count']?> / <?=(int)$cp['max_uses'] ?: '∞'?></td><td><?=!empty($cp['enabled']) ? '启用' : '停用'?></td></tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php elseif ($tab === 'commissions'): ?>
          <div class="card mb-4">
            <div style="display:flex;justify-content:space-between;align-items:center">
              <h2 style="margin:0">分销佣金台账（<?=count($comms)?>） · 伙伴前台：<a href="/partner" target="_blank"><code>/partner</code> ↗</a></h2>
              <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'commissions']))?>"><?=csrf_field()?><input type="hidden" name="pf_action" value="unfreeze_comm"><button class="btn btn-primary btn-sm">批量解冻到期佣金</button></form>
            </div>
            <table>
              <thead><tr><th>伙伴码</th><th>订单号</th><th>成交额</th><th>佣金</th><th>状态</th><th>解冻日</th></tr></thead>
              <tbody>
                <?php foreach ($comms as $cm): ?>
                <tr><td><code><?=htmlspecialchars((string)$cm['partner_code'])?></code></td><td><code><?=htmlspecialchars((string)$cm['order_no'])?></code></td><td>¥<?=number_format((float)$cm['order_amount'], 2)?></td><td>¥<?=number_format((float)$cm['commission_amount'], 2)?></td><td><strong><?=htmlspecialchars((string)$cm['status'])?></strong></td><td><?=htmlspecialchars(substr((string)$cm['freeze_until'], 0, 10))?></td></tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <div class="card">
            <h2>提现审批队列（<?=count($wds)?>）</h2>
            <table>
              <thead><tr><th>提现单</th><th>伙伴码</th><th>金额</th><th>收款账号</th><th>状态</th><th>审批</th></tr></thead>
              <tbody>
                <?php foreach ($wds as $w): ?>
                <tr>
                  <td><code><?=htmlspecialchars((string)$w['id'])?></code></td>
                  <td><code><?=htmlspecialchars((string)$w['partner_code'])?></code></td>
                  <td>¥<?=number_format((float)$w['amount'], 2)?></td>
                  <td><?=htmlspecialchars((string)$w['payout_account'])?></td>
                  <td><strong><?=htmlspecialchars((string)$w['status'])?></strong></td>
                  <td>
                    <?php if ($w['status'] === 'pending' || $w['status'] === 'approved'): ?>
                      <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'commissions']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="decide_wd"><input type="hidden" name="wd_id" value="<?=htmlspecialchars((string)$w['id'])?>"><input type="hidden" name="decision" value="paid"><button class="btn btn-primary btn-sm">打款完成</button></form>
                      <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'commissions']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="decide_wd"><input type="hidden" name="wd_id" value="<?=htmlspecialchars((string)$w['id'])?>"><input type="hidden" name="decision" value="rejected"><button class="btn btn-ghost btn-sm">驳回</button></form>
                    <?php else: ?><span class="muted"><?=htmlspecialchars((string)$w['operator'])?></span><?php endif; ?>
                  </td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php elseif ($tab === 'deliveries'): ?>
          <div class="card mb-4">
            <h2>虚拟货自动发货记录（License Key / 限时下载 / 电子发票，<?=count($deliveries)?>）</h2>
            <table>
              <thead><tr><th>订单号</th><th>买家</th><th>SKU</th><th>License Key</th><th>发票号</th><th>下载过期时间</th></tr></thead>
              <tbody>
                <?php foreach ($deliveries as $dv): ?>
                <tr>
                  <td><code><?=htmlspecialchars((string)$dv['order_no'])?></code></td>
                  <td><?=htmlspecialchars((string)$dv['email'])?></td>
                  <td><code><?=htmlspecialchars((string)$dv['product_slug'])?></code></td>
                  <td><code><?=htmlspecialchars((string)$dv['license_key'])?></code></td>
                  <td><code><?=htmlspecialchars((string)$dv['invoice_no'])?></code></td>
                  <td><?=htmlspecialchars(substr((string)$dv['expires_at'], 0, 19))?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <div class="card">
            <h2>实体商品发货状态机（待发货 → 已打包 → 已发出 → 已签收，<?=count($physicalShipments)?>）</h2>
            <?php if (!$physicalShipments): ?>
              <?=empty_state('暂无实体商品待发货单', '包含 physical_good 权益的 Offer 成交后将自动生成待发货记录，并支持在此推进打包 / 物流单号发货 / 签收闭环。', '查看订单列表', $mkUrl([$tabParam => 'orders']))?>
            <?php else: ?>
              <?php $shipLabels = ['pending_shipment' => '待发货', 'packed' => '已打包', 'shipped' => '已发出', 'delivered' => '已签收', 'cancelled' => '已取消']; ?>
              <table>
                <thead><tr><th>订单号</th><th>买家</th><th>商品</th><th>发货状态</th><th>物流信息</th><th>状态推进</th></tr></thead>
                <tbody>
                  <?php foreach ($physicalShipments as $ps): ?>
                  <tr>
                    <td><code><?=htmlspecialchars((string)$ps['order_no'])?></code></td>
                    <td><?=htmlspecialchars((string)$ps['email'])?></td>
                    <td><?=htmlspecialchars((string)$ps['entitlement_target'])?></td>
                    <td><span class="badge <?=$ps['fulfillment_status'] === 'delivered' ? 'badge-green' : 'badge-gray'?>"><?=htmlspecialchars($shipLabels[$ps['fulfillment_status']] ?? $ps['fulfillment_status'])?></span></td>
                    <td class="text-sm"><?=htmlspecialchars(trim(($ps['carrier'] ? $ps['carrier'] . ' · ' : '') . $ps['tracking_no']) ?: '-')?></td>
                    <td>
                      <?php if (!empty($ps['allowed_next'])): ?>
                        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'deliveries']))?>" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                          <?=csrf_field()?>
                          <input type="hidden" name="pf_action" value="shipment_transition">
                          <input type="hidden" name="grant_id" value="<?=htmlspecialchars((string)$ps['id'])?>">
                          <select name="next_status">
                            <?php foreach ($ps['allowed_next'] as $ns): ?>
                              <option value="<?=htmlspecialchars((string)$ns)?>"><?=htmlspecialchars($shipLabels[$ns] ?? $ns)?></option>
                            <?php endforeach; ?>
                          </select>
                          <input name="carrier" value="<?=htmlspecialchars((string)$ps['carrier'])?>" placeholder="快递公司" style="width:90px">
                          <input name="tracking_no" value="<?=htmlspecialchars((string)$ps['tracking_no'])?>" placeholder="物流单号" style="width:130px">
                          <button class="btn btn-primary btn-sm">推进</button>
                        </form>
                      <?php else: ?>
                        <span class="muted text-sm">终态</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        <?php elseif ($tab === 'sandbox'): $chCfg = pf_channels_config(); $siteBase = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', 'https://nownexts.com'), '/') : 'https://nownexts.com'; ?>
          <div class="card mb-4">
            <h2>1. ¥0.01 小额加密回调闭环自测（真实 RSA2 / AES-256-GCM / HMAC 验签）</h2>
            <p class="sub">无需商户私钥也可立即验证：系统在内存生成临时 2048 位 RSA / 32 字节 AES-256-GCM / HMAC 密钥，创建一笔 ¥0.01 订单并走真实回调验签 → 自动交付 License 与发票。</p>
            <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'sandbox']))?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
              <?=csrf_field()?>
              <input type="hidden" name="pf_action" value="run_penny_test">
              <select name="test_channel">
                <option value="alipay_rsa2">支付宝 RSA2（SHA256withRSA）</option>
                <option value="wechat_v3">微信支付 APIv3（RSA2048 + AES-256-GCM）</option>
                <option value="crypto">加密货币 USDT（HMAC-SHA256）</option>
                <option value="manual">人工确认通道</option>
              </select>
              <input type="email" name="test_email" value="penny-test@nownexts.com" placeholder="测试买家邮箱">
              <label style="font-size:13px"><input type="checkbox" name="auto_refund" value="1" checked> 测完自动退款回滚（不留脏账）</label>
              <button class="btn btn-primary btn-sm">▶ 立即跑 ¥0.01 闭环自测</button>
            </form>
            <?php if (is_array($pennyResult)): ?>
              <div style="margin-top:12px;padding:12px;border:1px solid var(--border);border-radius:10px;font-size:13px">
                <strong>结果：<?=!empty($pennyResult['ok']) ? '✓ 全链路通过' : '✗ 失败'?></strong> · 通道 <code><?=htmlspecialchars((string)$pennyResult['channel'])?></code> · 金额 ¥0.01 · 单号 <code><?=htmlspecialchars((string)($pennyResult['order_no'] ?? ''))?></code><br>
                <span class="muted">加密凭证：<?=htmlspecialchars((string)($pennyResult['crypto_proof'] ?? ''))?> · License: <code><?=htmlspecialchars((string)($pennyResult['license_key'] ?? ''))?></code> · 发票: <code><?=htmlspecialchars((string)($pennyResult['invoice_no'] ?? ''))?></code><?=!empty($pennyResult['auto_refunded']) ? ' · 已自动退款清理' : ''?></span>
              </div>
            <?php endif; ?>
          </div>

          <div class="card mb-4">
            <h2>2. 发起 ¥0.01 真实商户扫码测试（填入下方商户私钥后即可真扫）</h2>
            <p class="sub">异步回调地址（填进支付宝/微信商户后台）：<br>
              支付宝：<code><?=htmlspecialchars($siteBase . '/api/plugin/payflow-commerce/notify/alipay')?></code><br>
              微信 v3：<code><?=htmlspecialchars($siteBase . '/api/plugin/payflow-commerce/notify/wechat')?></code><br>
              加密货币：<code><?=htmlspecialchars($siteBase . '/api/plugin/payflow-commerce/notify/crypto')?></code>
            </p>
            <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'sandbox']))?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
              <?=csrf_field()?>
              <input type="hidden" name="pf_action" value="create_live_penny">
              <select name="live_channel">
                <option value="alipay_rsa2">支付宝 RSA2 (<?=!empty($chCfg['alipay_rsa2']['private_key']) ? '私钥已配' : '待填私钥'?>)</option>
                <option value="wechat_v3">微信 APIv3 (<?=!empty($chCfg['wechat_v3']['private_key']) ? '私钥已配' : '待填私钥'?>)</option>
                <option value="crypto">加密货币 USDT (<?=!empty($chCfg['crypto']['address']) ? '地址已配' : '待填地址'?>)</option>
              </select>
              <input type="email" name="live_email" value="penny-live@nownexts.com" placeholder="收票邮箱">
              <button class="btn btn-primary btn-sm">发起 ¥0.01 真单</button>
            </form>
            <?php if (is_array($liveIntent) && !empty($liveIntent['ok'])): ?>
              <div style="margin-top:12px;padding:12px;border:1px solid var(--border);border-radius:10px;word-break:break-all;font-size:13px">
                <strong>支付码 / URI：</strong><code><?=htmlspecialchars((string)($liveIntent['qr_code'] ?? ''))?></code>
              </div>
            <?php endif; ?>
          </div>

          <div class="card">
            <h2>3. 商户通道密钥配置（0600 落盘 · 留空保持原密钥不变）</h2>
            <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'sandbox']))?>" style="display:grid;gap:14px">
              <?=csrf_field()?>
              <input type="hidden" name="pf_action" value="save_channels">
              <fieldset style="border:1px solid var(--border);border-radius:10px;padding:12px">
                <legend style="font-weight:700;padding:0 6px">支付宝 RSA2 <?=!empty($chCfg['alipay_rsa2']['private_key']) ? '<span class="of-pill of-pill-ok">已配置私钥</span>' : ''?></legend>
                <label style="display:inline-block;margin-right:14px"><input type="checkbox" name="alipay_enabled" <?=!empty($chCfg['alipay_rsa2']['enabled']) ? 'checked' : ''?>> 启用</label>
                <label style="display:inline-block"><input type="checkbox" name="alipay_sandbox" <?=!empty($chCfg['alipay_rsa2']['sandbox']) ? 'checked' : ''?>> 沙箱环境（openapi-sandbox）</label>
                <div class="field"><label>AppID</label><input name="alipay_app_id" value="<?=htmlspecialchars((string)$chCfg['alipay_rsa2']['app_id'])?>" placeholder="202100..."></div>
                <div class="field"><label>应用私钥（RSA2 PEM 或纯 Base64，留空不改）</label><textarea name="alipay_private_key" rows="2" placeholder="已配置时留空即可"></textarea></div>
                <div class="field"><label>支付宝公钥（用于异步回调验签，留空不改）</label><textarea name="alipay_public_key" rows="2" placeholder="已配置时留空即可"></textarea></div>
              </fieldset>
              <fieldset style="border:1px solid var(--border);border-radius:10px;padding:12px">
                <legend style="font-weight:700;padding:0 6px">微信支付 APIv3 <?=!empty($chCfg['wechat_v3']['private_key']) ? '<span class="of-pill of-pill-ok">已配置私钥</span>' : ''?></legend>
                <label style="display:block;margin-bottom:8px"><input type="checkbox" name="wechat_enabled" <?=!empty($chCfg['wechat_v3']['enabled']) ? 'checked' : ''?>> 启用</label>
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px">
                  <div class="field"><label>AppID</label><input name="wechat_app_id" value="<?=htmlspecialchars((string)$chCfg['wechat_v3']['app_id'])?>"></div>
                  <div class="field"><label>商户号 MchID</label><input name="wechat_mch_id" value="<?=htmlspecialchars((string)$chCfg['wechat_v3']['mch_id'])?>"></div>
                  <div class="field"><label>商户证书序列号</label><input name="wechat_serial_no" value="<?=htmlspecialchars((string)$chCfg['wechat_v3']['serial_no'])?>"></div>
                  <div class="field"><label>APIv3 密钥（32 字节，留空不改）</label><input type="password" name="wechat_api_v3_key" placeholder="留空不改"></div>
                </div>
                <div class="field"><label>商户私钥 PEM（apiclient_key.pem，留空不改）</label><textarea name="wechat_private_key" rows="2"></textarea></div>
                <div class="field"><label>微信平台证书公钥 PEM（用于回调验签，留空不改）</label><textarea name="wechat_platform_cert" rows="2"></textarea></div>
              </fieldset>
              <fieldset style="border:1px solid var(--border);border-radius:10px;padding:12px">
                <legend style="font-weight:700;padding:0 6px">加密货币 USDT <?=!empty($chCfg['crypto']['address']) ? '<span class="of-pill of-pill-ok">已配置地址</span>' : ''?></legend>
                <label style="display:block;margin-bottom:8px"><input type="checkbox" name="crypto_enabled" <?=!empty($chCfg['crypto']['enabled']) ? 'checked' : ''?>> 启用</label>
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px">
                  <div class="field"><label>币种网络</label><input name="crypto_currency" value="<?=htmlspecialchars((string)$chCfg['crypto']['currency'])?>"></div>
                  <div class="field"><label>静态收款地址</label><input name="crypto_address" value="<?=htmlspecialchars((string)$chCfg['crypto']['address'])?>" placeholder="T... / 0x..."></div>
                  <div class="field"><label>参考汇率（CNY）</label><input type="number" step="0.01" name="crypto_rate_cny" value="<?=htmlspecialchars((string)$chCfg['crypto']['rate_cny'])?>"></div>
                  <div class="field"><label>链上回调 HMAC Secret</label><input type="password" name="crypto_notify_secret" placeholder="留空不改"></div>
                </div>
              </fieldset>
              <button class="btn btn-primary" style="width:fit-content">安全保存通道配置</button>
            </form>
          </div>
        <?php else: ?>
          <div class="card">
            <h2>通道密钥、原生收银台开关与 SKU 映射</h2>
            <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'config']))?>">
              <?=csrf_field()?>
              <input type="hidden" name="pf_action" value="save_config">
              <label style="display:block;margin:8px 0"><input type="checkbox" name="native_checkout_enabled" <?=!empty($cfg['native_checkout_enabled']) ? 'checked' : ''?>> 启用 OpenFlow 原生四通道收银台（无需外部 PayFlow 容器）</label>
              <div class="field"><label>Webhook HMAC Secret</label><input type="password" name="webhook_secret" value="<?=htmlspecialchars((string)($cfg['webhook_secret'] ?? ''))?>"></div>
              <div class="field"><label>商品 SKU → OpenFlow 会员等级映射（每行一条 <code>sku=level</code>）</label><textarea name="sku_level_map" rows="3"><?=htmlspecialchars(implode("\n", $mapLines))?></textarea></div>
              <div class="field"><label>可选外部 PayFlow 地址（纯原生运行留空）</label><input name="upstream" value="<?=htmlspecialchars((string)($cfg['upstream'] ?? ''))?>"></div>
              <div class="field"><label>可选外部公网地址（纯原生运行留空）</label><input name="public_url" value="<?=htmlspecialchars((string)($cfg['public_url'] ?? ''))?>"></div>
              <div class="field"><label>API Key</label><input type="password" name="api_key" value="<?=htmlspecialchars((string)($cfg['api_key'] ?? ''))?>"></div>
              <label style="display:block;margin:8px 0"><input type="checkbox" name="inject_checkout_js" <?=!empty($cfg['inject_checkout_js']) ? 'checked' : ''?>> 前台注入外部 checkout.js</label>
              <button class="btn btn-primary">保存配置</button>
            </form>
          </div>
          <?php $pfSite = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', 'https://nownexts.com'), '/') : 'https://nownexts.com'; ?>
          <div class="card" style="margin-top:16px">
            <h2>跨站一行嵌入式收银台（<code>payflow-embed.js</code>）</h2>
            <p class="text-sm text-muted">在任意外部静态页或独立落地页贴入以下两行，即可弹出 PayFlow 跨站收银台并直连 <code>/api/payflow-embed.php</code> 下单与分佣归因：</p>
            <pre style="padding:12px;border-radius:8px;background:var(--surface-2);overflow:auto;font-size:12px"><?=htmlspecialchars("<script src=\"{$pfSite}/assets/payflow-embed.js\" data-origin=\"{$pfSite}\"></script>\n<button data-payflow-buy data-product=\"pro-course\" data-price=\"199\" data-title=\"AI 训练营\">立即购买</button>")?></pre>
          </div>
        <?php endif; ?>
        <?php
    }
}
