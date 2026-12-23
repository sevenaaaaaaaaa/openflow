<?php
declare(strict_types=1);
/**
 * PayFlowFinance —— 统一财务看板引擎（收入 · 退款 · 续费 · 佣金 · CSV 对账单，Batch 4）
 *
 * 设计要点：
 *   1. 严格去重合并 PayFlow（pf_orders）与历史商城订单（orders / shop/orders.json），杜绝 cart_* 重复记账；
 *   2. 口径清晰：gross_collected（总收款） - refunded_amount（退款额） = net_revenue（净收入）；
 *   3. 统一订阅续费指标：MRR / ARR / 风险 MRR（past_due + grace + pending_cancel）/ 续费收入 / 已签约代扣数；
 *   4. 佣金与提现负债快照（冻结中 + 可提现 = 应付未结佣金负债）+ 退款回扣（clawed_back）+ 伙伴排行；
 *   5. 按日财务趋势与 UTF-8 BOM CSV 财务对账单导出。
 */

require_once __DIR__ . '/PayFlowCommerce.php';
require_once __DIR__ . '/PayFlowExceptions.php';

if (!function_exists('pf_finance_collect_orders')) {

    /**
     * 收集去重后的全站统一订单列表（pf_orders 为主，补齐未进入 pf_orders 的旧商城订单）
     *
     * @return array{orders:list<array<string,mixed>>,deduped_legacy:int}
     */
    function pf_finance_collect_orders(): array {
        pf_commerce_ensure();
        $map = [];
        $deduped = 0;

        foreach (Database::query("SELECT * FROM pf_orders ORDER BY created_at DESC") as $r) {
            $no = (string)$r['order_no'];
            $isRenewal = str_starts_with($no, 'RNW-') || str_starts_with((string)$r['product_slug'], 'subscription:');
            $map[$no] = [
                'order_no'        => $no,
                'source'          => 'payflow',
                'email'           => (string)$r['email'],
                'product_slug'    => (string)$r['product_slug'],
                'amount'          => round((float)$r['amount'], 2),
                'original_amount' => round((float)($r['original_amount'] ?: $r['amount']), 2),
                'discount_amount' => round((float)($r['discount_amount'] ?? 0), 2),
                'refund_amount'   => ((string)$r['status'] === 'refunded') ? round((float)$r['amount'], 2) : 0.0,
                'currency'        => (string)($r['currency'] ?: 'CNY'),
                'channel'         => (string)($r['channel'] ?: 'manual'),
                'status'          => (string)$r['status'],
                'ref_code'        => (string)($r['ref_code'] ?? ''),
                'is_renewal'      => $isRenewal,
                'paid_at'         => (string)($r['paid_at'] ?? ''),
                'refunded_at'     => (string)($r['refunded_at'] ?? ''),
                'created_at'      => (string)($r['created_at'] ?? ''),
            ];
        }

        // 合并旧 SQLite orders 表（若存在）
        try {
            $hasLegacyTbl = Database::query("SELECT name FROM sqlite_master WHERE type='table' AND name='orders'");
            if ($hasLegacyTbl) {
                foreach (Database::query("SELECT * FROM orders ORDER BY created_at DESC") as $o) {
                    $id = (string)($o['id'] ?? '');
                    if ($id === '') continue;
                    if (isset($map[$id])) {
                        $deduped++;
                        continue;
                    }
                    $st = (string)($o['status'] ?? 'pending');
                    $amt = round((float)($o['amount'] ?? 0), 2);
                    $refAmt = ($st === 'refunded') ? round((float)($o['refund_amount'] ?? $amt), 2) : 0.0;
                    $ch = trim((string)($o['payment_method'] ?? '')) ?: 'legacy_shop';
                    $map[$id] = [
                        'order_no'        => $id,
                        'source'          => 'legacy_sqlite',
                        'email'           => (string)($o['email'] ?? ($o['member_id'] ?? '')),
                        'product_slug'    => (string)($o['product_id'] ?? ($o['course_id'] ?? ($o['goods_type'] ?? 'shop'))),
                        'amount'          => $amt,
                        'original_amount' => round((float)($o['original_amount'] ?? $amt), 2),
                        'discount_amount' => round((float)($o['coupon_discount'] ?? 0), 2),
                        'refund_amount'   => $refAmt,
                        'currency'        => 'CNY',
                        'channel'         => $ch,
                        'status'          => $st === 'shipped' ? 'paid' : $st,
                        'ref_code'        => (string)($o['referrer_id'] ?? ''),
                        'is_renewal'      => !empty($o['plan_id']) || ($o['goods_type'] ?? '') === 'subscription',
                        'paid_at'         => (string)($o['paid_at'] ?? ''),
                        'refunded_at'     => (string)($o['refunded_at'] ?? ''),
                        'created_at'      => (string)($o['created_at'] ?? ''),
                    ];
                }
            }
        } catch (\Throwable $e) {}

        // 合并旧 JSON 商城订单（仅补入尚未出现的订单）
        $jsonFile = defined('DATA_DIR') ? (DATA_DIR . '/shop/orders.json') : '';
        if ($jsonFile !== '' && is_file($jsonFile) && function_exists('json_read')) {
            foreach ((array)json_read($jsonFile) as $j) {
                if (!is_array($j)) continue;
                $id = (string)($j['id'] ?? '');
                if ($id === '') continue;
                if (isset($map[$id])) {
                    $deduped++;
                    continue;
                }
                $st = (string)($j['status'] ?? 'pending');
                $amt = round((float)($j['total'] ?? $j['amount'] ?? 0), 2);
                $refAmt = ($st === 'refunded') ? round((float)($j['refund_amount'] ?? $amt), 2) : 0.0;
                $ch = trim((string)($j['payment_method'] ?? '')) ?: 'legacy_json';
                $map[$id] = [
                    'order_no'        => $id,
                    'source'          => 'legacy_json',
                    'email'           => (string)($j['email'] ?? ($j['member_id'] ?? '')),
                    'product_slug'    => (string)($j['product_slug'] ?? ($j['plan_id'] ?? ($j['course_id'] ?? 'shop'))),
                    'amount'          => $amt,
                    'original_amount' => round((float)($j['original_amount'] ?? $amt), 2),
                    'discount_amount' => round((float)($j['coupon_discount'] ?? 0), 2),
                    'refund_amount'   => $refAmt,
                    'currency'        => (string)($j['currency'] ?? 'CNY'),
                    'channel'         => $ch,
                    'status'          => $st === 'shipped' ? 'paid' : $st,
                    'ref_code'        => (string)($j['referrer_id'] ?? ''),
                    'is_renewal'      => !empty($j['plan_id']) || ($j['type'] ?? '') === 'subscription' || ($j['goods_type'] ?? '') === 'subscription',
                    'paid_at'         => (string)($j['paid_at'] ?? ''),
                    'refunded_at'     => (string)($j['refunded_at'] ?? ''),
                    'created_at'      => (string)($j['created_at'] ?? ''),
                ];
            }
        }

        return ['orders' => array_values($map), 'deduped_legacy' => $deduped];
    }

    function pf_finance_day_of(string $ts): string {
        $ts = trim($ts);
        if ($ts === '') return '';
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $ts, $m)) return $m[1];
        $t = strtotime($ts);
        return $t ? date('Y-m-d', $t) : '';
    }

    /**
     * 统一财务看板汇总（收入、退款、续费、佣金、渠道拆解、日趋势）
     *
     * @param array<string,mixed> $opts days(int=30, 0=全部), from(Y-m-d), to(Y-m-d), now_ts(int)
     * @return array<string,mixed>
     */
    function pf_finance_dashboard(array $opts = []): array {
        pf_commerce_ensure();
        $now = isset($opts['now_ts']) ? (int)$opts['now_ts'] : time();
        $days = array_key_exists('days', $opts) ? max(0, (int)$opts['days']) : 30;
        $toDay = trim((string)($opts['to'] ?? '')) ?: date('Y-m-d', $now);
        $fromDay = trim((string)($opts['from'] ?? ''));
        if ($fromDay === '' && $days > 0) {
            $fromDay = date('Y-m-d', $now - ($days - 1) * 86400);
        }
        $inWindow = static function (string $day) use ($fromDay, $toDay): bool {
            if ($day === '') return $fromDay === '';
            if ($fromDay !== '' && $day < $fromDay) return false;
            if ($toDay !== '' && $day > $toDay) return false;
            return true;
        };

        $collected = pf_finance_collect_orders();
        $allOrders = $collected['orders'];

        $rev = [
            'collected_orders' => 0,
            'paid_orders'      => 0,
            'refunded_orders'  => 0,
            'pending_orders'   => 0,
            'gross_collected'  => 0.0,
            'discount_total'   => 0.0,
            'refunded_amount'  => 0.0,
            'net_revenue'      => 0.0,
            'pending_amount'   => 0.0,
            'refund_rate'      => 0.0,
            'avg_order_value'  => 0.0,
            'renewal_orders'   => 0,
            'renewal_gross'    => 0.0,
            'renewal_refunded' => 0.0,
            'renewal_net'      => 0.0,
            'deduped_legacy'   => $collected['deduped_legacy'],
        ];

        $byChannel = [];
        $daily = [];
        $windowOrders = [];

        foreach ($allOrders as $o) {
            $st = (string)$o['status'];
            $amt = (float)$o['amount'];
            $refAmt = (float)$o['refund_amount'];
            $paidDay = pf_finance_day_of((string)($o['paid_at'] ?: $o['created_at']));
            $refDay = pf_finance_day_of((string)($o['refunded_at'] ?: $o['created_at']));
            $createdDay = pf_finance_day_of((string)$o['created_at']);
            $ch = (string)$o['channel'];

            $matched = false;

            if ($st === 'paid' && $inWindow($paidDay)) {
                $matched = true;
                $rev['collected_orders']++;
                $rev['paid_orders']++;
                $rev['gross_collected'] += $amt;
                $rev['discount_total'] += (float)$o['discount_amount'];
                if ($o['is_renewal']) {
                    $rev['renewal_orders']++;
                    $rev['renewal_gross'] += $amt;
                }
                if (!isset($byChannel[$ch])) {
                    $byChannel[$ch] = ['channel' => $ch, 'paid_orders' => 0, 'refunded_orders' => 0, 'gross' => 0.0, 'refunded' => 0.0, 'net' => 0.0];
                }
                $byChannel[$ch]['paid_orders']++;
                $byChannel[$ch]['gross'] += $amt;

                if ($paidDay !== '') {
                    $daily[$paidDay] ??= ['day' => $paidDay, 'gross' => 0.0, 'refunded' => 0.0, 'renewal' => 0.0, 'commission' => 0.0, 'net' => 0.0, 'orders' => 0];
                    $daily[$paidDay]['gross'] += $amt;
                    $daily[$paidDay]['orders']++;
                    if ($o['is_renewal']) $daily[$paidDay]['renewal'] += $amt;
                }
            } elseif ($st === 'refunded') {
                $paidIn = $inWindow($paidDay);
                $refIn = $inWindow($refDay);
                if ($paidIn || $refIn) $matched = true;
                if ($paidIn) {
                    $rev['collected_orders']++;
                    $rev['gross_collected'] += $amt;
                    $rev['discount_total'] += (float)$o['discount_amount'];
                    if ($o['is_renewal']) {
                        $rev['renewal_orders']++;
                        $rev['renewal_gross'] += $amt;
                    }
                    if (!isset($byChannel[$ch])) {
                        $byChannel[$ch] = ['channel' => $ch, 'paid_orders' => 0, 'refunded_orders' => 0, 'gross' => 0.0, 'refunded' => 0.0, 'net' => 0.0];
                    }
                    $byChannel[$ch]['gross'] += $amt;
                    if ($paidDay !== '') {
                        $daily[$paidDay] ??= ['day' => $paidDay, 'gross' => 0.0, 'refunded' => 0.0, 'renewal' => 0.0, 'commission' => 0.0, 'net' => 0.0, 'orders' => 0];
                        $daily[$paidDay]['gross'] += $amt;
                        $daily[$paidDay]['orders']++;
                        if ($o['is_renewal']) $daily[$paidDay]['renewal'] += $amt;
                    }
                }
                if ($refIn) {
                    $rev['refunded_orders']++;
                    $rev['refunded_amount'] += $refAmt;
                    if ($o['is_renewal']) $rev['renewal_refunded'] += $refAmt;
                    if (!isset($byChannel[$ch])) {
                        $byChannel[$ch] = ['channel' => $ch, 'paid_orders' => 0, 'refunded_orders' => 0, 'gross' => 0.0, 'refunded' => 0.0, 'net' => 0.0];
                    }
                    $byChannel[$ch]['refunded_orders']++;
                    $byChannel[$ch]['refunded'] += $refAmt;
                    if ($refDay !== '') {
                        $daily[$refDay] ??= ['day' => $refDay, 'gross' => 0.0, 'refunded' => 0.0, 'renewal' => 0.0, 'commission' => 0.0, 'net' => 0.0, 'orders' => 0];
                        $daily[$refDay]['refunded'] += $refAmt;
                    }
                }
            } elseif ($st === 'pending' && $inWindow($createdDay)) {
                $matched = true;
                $rev['pending_orders']++;
                $rev['pending_amount'] += $amt;
            }

            if ($matched) $windowOrders[] = $o;
        }

        $rev['gross_collected'] = round($rev['gross_collected'], 2);
        $rev['discount_total'] = round($rev['discount_total'], 2);
        $rev['refunded_amount'] = round($rev['refunded_amount'], 2);
        $rev['net_revenue'] = round($rev['gross_collected'] - $rev['refunded_amount'], 2);
        $rev['pending_amount'] = round($rev['pending_amount'], 2);
        $rev['refund_rate'] = $rev['gross_collected'] > 0 ? round(($rev['refunded_amount'] / $rev['gross_collected']) * 100, 2) : 0.0;
        $rev['avg_order_value'] = $rev['collected_orders'] > 0 ? round($rev['gross_collected'] / $rev['collected_orders'], 2) : 0.0;
        $rev['renewal_gross'] = round($rev['renewal_gross'], 2);
        $rev['renewal_refunded'] = round($rev['renewal_refunded'], 2);
        $rev['renewal_net'] = round($rev['renewal_gross'] - $rev['renewal_refunded'], 2);

        foreach ($byChannel as &$c) {
            $c['gross'] = round($c['gross'], 2);
            $c['refunded'] = round($c['refunded'], 2);
            $c['net'] = round($c['gross'] - $c['refunded'], 2);
            $c['share_pct'] = $rev['gross_collected'] > 0 ? round(($c['gross'] / $rev['gross_collected']) * 100, 1) : 0.0;
        }
        unset($c);
        usort($byChannel, static fn(array $a, array $b) => $b['gross'] <=> $a['gross']);

        // ── 2. 订阅与续费健康度 ──
        $subs = Database::query("SELECT s.*, m.state AS mandate_state FROM pf_subscriptions s LEFT JOIN pf_mandates m ON s.id = m.subscription_id");
        $subMetrics = [
            'total'          => count($subs),
            'active'         => 0,
            'past_due'       => 0,
            'grace'          => 0,
            'pending_cancel' => 0,
            'downgraded'     => 0,
            'expired'        => 0,
            'cancelled'      => 0,
            'mandate_active' => 0,
            'expiring_7d'    => 0,
            'mrr'            => 0.0,
            'arr'            => 0.0,
            'at_risk_mrr'    => 0.0,
        ];
        foreach ($subs as $s) {
            $st = (string)$s['status'];
            if (isset($subMetrics[$st])) $subMetrics[$st]++;
            if (($s['mandate_state'] ?? '') === 'active') $subMetrics['mandate_active']++;
            $daysPlan = max(1, (int)($s['plan_days'] ?? 30));
            $monthly = (float)$s['amount'] * 30.0 / $daysPlan;
            if (in_array($st, ['active', 'pending_cancel'], true)) {
                $subMetrics['mrr'] += $monthly;
                $endTs = strtotime((string)$s['current_period_end']) ?: 0;
                if ($endTs > $now && ($endTs - $now) <= 7 * 86400) {
                    $subMetrics['expiring_7d']++;
                }
            }
            if (in_array($st, ['past_due', 'grace', 'pending_cancel'], true)) {
                $subMetrics['at_risk_mrr'] += $monthly;
            }
        }
        $subMetrics['mrr'] = round($subMetrics['mrr'], 2);
        $subMetrics['arr'] = round($subMetrics['mrr'] * 12, 2);
        $subMetrics['at_risk_mrr'] = round($subMetrics['at_risk_mrr'], 2);

        // ── 3. 佣金与提现负债 ──
        $comms = Database::query("SELECT * FROM pf_commissions ORDER BY created_at DESC");
        $wds = Database::query("SELECT * FROM pf_withdrawals ORDER BY created_at DESC");
        $commMetrics = [
            'period_generated'   => 0.0,
            'period_clawed_back' => 0.0,
            'period_net'         => 0.0,
            'frozen'             => 0.0,
            'available'          => 0.0,
            'withdrawn'          => 0.0,
            'clawed_back_total'  => 0.0,
            'unpaid_liability'   => 0.0,
            'pending_wd_count'   => 0,
            'pending_wd_amount'  => 0.0,
            'paid_wd_amount'     => 0.0,
        ];
        $partners = [];
        foreach ($comms as $cm) {
            $amt = (float)$cm['commission_amount'];
            $st = (string)$cm['status'];
            $day = pf_finance_day_of((string)$cm['created_at']);
            $pcode = (string)$cm['partner_code'];
            $partners[$pcode] ??= ['partner_code' => $pcode, 'orders' => 0, 'gmv' => 0.0, 'frozen' => 0.0, 'available' => 0.0, 'withdrawn' => 0.0, 'clawed_back' => 0.0, 'net_commission' => 0.0];
            $partners[$pcode]['orders']++;
            if ($st !== 'clawed_back') $partners[$pcode]['gmv'] += (float)$cm['order_amount'];
            if ($st === 'frozen') { $commMetrics['frozen'] += $amt; $partners[$pcode]['frozen'] += $amt; }
            elseif ($st === 'available') { $commMetrics['available'] += $amt; $partners[$pcode]['available'] += $amt; }
            elseif ($st === 'withdrawn') { $commMetrics['withdrawn'] += $amt; $partners[$pcode]['withdrawn'] += $amt; }
            elseif ($st === 'clawed_back') { $commMetrics['clawed_back_total'] += $amt; $partners[$pcode]['clawed_back'] += $amt; }

            if ($inWindow($day)) {
                $commMetrics['period_generated'] += $amt;
                if ($st === 'clawed_back') {
                    $commMetrics['period_clawed_back'] += $amt;
                } else {
                    $commMetrics['period_net'] += $amt;
                    if ($day !== '') {
                        $daily[$day] ??= ['day' => $day, 'gross' => 0.0, 'refunded' => 0.0, 'renewal' => 0.0, 'commission' => 0.0, 'net' => 0.0, 'orders' => 0];
                        $daily[$day]['commission'] += $amt;
                    }
                }
            }
        }
        foreach ($wds as $w) {
            $st = (string)$w['status'];
            $amt = (float)$w['amount'];
            if (in_array($st, ['pending', 'approved'], true)) {
                $commMetrics['pending_wd_count']++;
                $commMetrics['pending_wd_amount'] += $amt;
            } elseif ($st === 'paid') {
                $commMetrics['paid_wd_amount'] += $amt;
            }
        }
        foreach (['period_generated', 'period_clawed_back', 'period_net', 'frozen', 'available', 'withdrawn', 'clawed_back_total', 'pending_wd_amount', 'paid_wd_amount'] as $k) {
            $commMetrics[$k] = round($commMetrics[$k], 2);
        }
        $commMetrics['unpaid_liability'] = round($commMetrics['frozen'] + $commMetrics['available'], 2);

        foreach ($partners as &$pt) {
            foreach (['gmv', 'frozen', 'available', 'withdrawn', 'clawed_back'] as $pk) $pt[$pk] = round($pt[$pk], 2);
            $pt['net_commission'] = round($pt['frozen'] + $pt['available'] + $pt['withdrawn'], 2);
        }
        unset($pt);
        usort($partners, static fn(array $a, array $b) => $b['net_commission'] <=> $a['net_commission']);

        // ── 4. 每日财务流水 ──
        ksort($daily);
        foreach ($daily as &$d) {
            $d['gross'] = round($d['gross'], 2);
            $d['refunded'] = round($d['refunded'], 2);
            $d['renewal'] = round($d['renewal'], 2);
            $d['commission'] = round($d['commission'], 2);
            $d['net'] = round($d['gross'] - $d['refunded'], 2);
        }
        unset($d);

        $netRetained = round($rev['net_revenue'] - $commMetrics['period_net'], 2);
        $excSummary = pf_exceptions_summary();

        return [
            'window'               => ['days' => $days, 'from' => $fromDay, 'to' => $toDay],
            'revenue'              => $rev,
            'net_retained_revenue' => $netRetained,
            'subscriptions'        => $subMetrics,
            'commissions'          => $commMetrics,
            'by_channel'           => array_values($byChannel),
            'top_partners'         => array_slice(array_values($partners), 0, 20),
            'daily_series'         => array_values($daily),
            'exceptions'           => $excSummary,
            'window_orders_count'  => count($windowOrders),
        ];
    }

    /**
     * 导出指定时间窗口内的统一财务对账单 CSV（带 UTF-8 BOM，防公式注入）
     *
     * @param array<string,mixed> $opts
     */
    function pf_finance_export_csv(array $opts = []): string {
        $dash = pf_finance_dashboard($opts);
        $from = (string)$dash['window']['from'];
        $to = (string)$dash['window']['to'];
        $collected = pf_finance_collect_orders();

        $fp = fopen('php://temp', 'r+');
        if ($fp === false) return '';
        fwrite($fp, "\xEF\xBB\xBF");
        fputcsv($fp, ['订单号', '来源', '渠道', '买家', '商品SKU', '状态', '是否续费', '原价', '优惠', '实付金额', '退款金额', '币种', '推荐码', '创建时间', '支付时间', '退款时间'], ',', '"', '');

        $safe = static function (string $s): string {
            return ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) ? ("'" . $s) : $s;
        };

        foreach ($collected['orders'] as $o) {
            $day = pf_finance_day_of((string)($o['paid_at'] ?: ($o['refunded_at'] ?: $o['created_at'])));
            if ($from !== '' && $day !== '' && $day < $from) continue;
            if ($to !== '' && $day !== '' && $day > $to) continue;
            fputcsv($fp, [
                $safe((string)$o['order_no']),
                (string)$o['source'],
                (string)$o['channel'],
                $safe((string)$o['email']),
                $safe((string)$o['product_slug']),
                (string)$o['status'],
                $o['is_renewal'] ? '是' : '否',
                number_format((float)$o['original_amount'], 2, '.', ''),
                number_format((float)$o['discount_amount'], 2, '.', ''),
                number_format((float)$o['amount'], 2, '.', ''),
                number_format((float)$o['refund_amount'], 2, '.', ''),
                (string)$o['currency'],
                $safe((string)$o['ref_code']),
                (string)$o['created_at'],
                (string)$o['paid_at'],
                (string)$o['refunded_at'],
            ], ',', '"', '');
        }
        rewind($fp);
        $csv = (string)stream_get_contents($fp);
        fclose($fp);
        return $csv;
    }
}
