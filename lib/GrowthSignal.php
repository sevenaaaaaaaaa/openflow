<?php
declare(strict_types=1);
/**
 * GrowthSignal —— 传出神经第一环：成交反哺 CDP（并支持退款回冲）
 *
 * 【它解决什么】事件总线(flow_handle)长期"只进不出"：purchase / crm_stage_change(won)
 * 发上总线，却没人把"这单真成交、来自哪个来源/分群、值多少钱"写回 CDP。
 * 于是 CDP 只知道"谁访问多"，不知道"谁真值钱"——这是要纠正的偏差。
 *
 * 【它做什么】成交发生时（旁路订阅，全程 try/catch，绝不影响成交本身）：
 *   1. 给 CDP 客户累加 LTV（cdp_add_ltv）——这条画像"真金白银"值多少；
 *   2. 写结构化成交信号到客户 props（成交次数/累计金额/最近来源/最近分群/时间）；
 *   3. 打成交来源/分群标签，便于分群回看；
 *   4. 追加到"成交真相账本"data/growth/conversions.json——按【来源】【分群】聚合
 *      成交次数与金额。这份账本回答"哪个来源/分群真的转化成收入"（而非只是访问多），
 *      是喂给 MA/Content 决策、以及 P0-3 中枢大脑的"真相源"；
 *   5. 记一条成交流水（data/growth/txns/<order_id>.json），退款时据此精确回冲。
 *
 * 【退款必须回冲】经营要看真实财务状态：退款后 LTV 与账本要按实际退款金额倒扣，
 *   幂等（同一笔不重复扣）、可部分退款（只减金额、成交次数在全额退完时才减）、
 *   未记账的订单退款不凭空虚减。
 *
 * 【币种】LTV 与主账本只累加人民币；其它币种各自成账（conversions-<CUR>.json），
 *   金额写进 props 的 won_value_total_<CUR>，不做假汇率换算。
 *
 * 账本聚合逻辑(growth_conv_apply / growth_conv_revert / growth_conversion_truth)是纯函数，可独立测试。
 * 数据：data/growth/conversions.json（运行时生成）、data/growth/txns/*.json（成交流水）。
 */

if (!function_exists('growth_conv_ledger_file')) {
    function growth_conv_ledger_file(): string {
        return DATA_DIR . '/growth/conversions.json';
    }
}

/** 按币种取账本文件：CNY 走主账本，其它币种各自成账，避免不同币种金额相加 */
if (!function_exists('growth_ledger_file_for')) {
    function growth_ledger_file_for(string $currency = 'CNY'): string {
        $cur = strtoupper(trim($currency));
        if ($cur === '' || $cur === 'CNY') return growth_conv_ledger_file();
        return DATA_DIR . '/growth/conversions-' . preg_replace('/[^A-Z0-9]/', '', $cur) . '.json';
    }
}

if (!function_exists('growth_conv_blank')) {
    function growth_conv_blank(): array {
        return ['sources' => [], 'segments' => [], 'total' => ['count' => 0, 'revenue' => 0.0], 'updated_at' => ''];
    }
}

if (!function_exists('growth_conv_apply')) {
    /**
     * 纯函数：把一次成交并入账本，返回更新后的账本。不做 IO。
     * 空的来源/分群归一到占位键，保证"未归因"也可见、不丢数。
     */
    function growth_conv_apply(array $ledger, string $source, string $segment, float $amount, string $now = ''): array {
        if (empty($ledger['sources']))  $ledger = growth_conv_blank();
        $source  = trim($source)  !== '' ? trim($source)  : '(未归因来源)';
        $segment = trim($segment) !== '' ? trim($segment) : '(未分群)';
        $amount  = max(0.0, $amount);

        foreach ([['sources', $source], ['segments', $segment]] as [$dim, $key]) {
            $row = $ledger[$dim][$key] ?? ['count' => 0, 'revenue' => 0.0];
            $row['count']   = (int)$row['count'] + 1;
            $row['revenue'] = round((float)$row['revenue'] + $amount, 2);
            $ledger[$dim][$key] = $row;
        }
        $ledger['total']['count']   = (int)($ledger['total']['count'] ?? 0) + 1;
        $ledger['total']['revenue'] = round((float)($ledger['total']['revenue'] ?? 0) + $amount, 2);
        $ledger['updated_at'] = $now !== '' ? $now : date('Y-m-d H:i:s');
        return $ledger;
    }
}

if (!function_exists('growth_conv_revert')) {
    /**
     * 纯函数：把一次退款从账本回冲（金额夹到 0，不允许变负）。
     * $dropCount=false 表示部分退款：只减金额，成交次数等全额退完才减。
     * 账本里没记过的来源/分群不会被凭空虚减。
     */
    function growth_conv_revert(array $ledger, string $source, string $segment, float $amount, bool $dropCount = true, string $now = ''): array {
        if (empty($ledger['sources'])) $ledger = growth_conv_blank();
        $source  = trim($source)  !== '' ? trim($source)  : '(未归因来源)';
        $segment = trim($segment) !== '' ? trim($segment) : '(未分群)';
        $amount  = max(0.0, $amount);

        foreach ([['sources', $source], ['segments', $segment]] as [$dim, $key]) {
            if (!isset($ledger[$dim][$key])) continue;
            $row = $ledger[$dim][$key];
            $row['revenue'] = round(max(0.0, (float)($row['revenue'] ?? 0) - $amount), 2);
            if ($dropCount) $row['count'] = max(0, (int)($row['count'] ?? 0) - 1);
            $ledger[$dim][$key] = $row;
        }
        $ledger['total']['revenue'] = round(max(0.0, (float)($ledger['total']['revenue'] ?? 0) - $amount), 2);
        if ($dropCount) $ledger['total']['count'] = max(0, (int)($ledger['total']['count'] ?? 0) - 1);
        $ledger['updated_at'] = $now !== '' ? $now : date('Y-m-d H:i:s');
        return $ledger;
    }
}

if (!function_exists('growth_conv_read_file')) {
    function growth_conv_read_file(string $file): array {
        if (!is_file($file)) return growth_conv_blank();
        $d = json_decode((string)file_get_contents($file), true);
        if (is_array($d) && (isset($d['sources']) || isset($d['total']))) return $d;
        return growth_conv_blank();
    }
}

if (!function_exists('growth_conv_write_file')) {
    function growth_conv_write_file(string $file, array $ledger): void {
        @mkdir(dirname($file), 0777, true);
        @file_put_contents($file, json_encode($ledger, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}

if (!function_exists('growth_conv_read')) {
    function growth_conv_read(): array {
        return growth_conv_read_file(growth_conv_ledger_file());
    }
}

if (!function_exists('growth_txn_dir')) {
    function growth_txn_dir(): string { return DATA_DIR . '/growth/txns'; }
}
if (!function_exists('growth_txn_file')) {
    function growth_txn_file(string $key): string {
        return growth_txn_dir() . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $key) . '.json';
    }
}
if (!function_exists('growth_txn_read')) {
    function growth_txn_read(string $key): ?array {
        if (trim($key) === '') return null;
        $f = growth_txn_file($key);
        if (!is_file($f)) return null;
        $d = json_decode((string)file_get_contents($f), true);
        return is_array($d) ? $d : null;
    }
}
if (!function_exists('growth_txn_write')) {
    function growth_txn_write(string $key, array $rec): void {
        $dir = growth_txn_dir();
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        @file_put_contents(growth_txn_file($key), json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}

if (!function_exists('growth_conversion_truth')) {
    /**
     * 读账本并排名：每个维度按收入降序，附均单价。供 UI / 大脑消费。
     * 这就是"成交真相"——谁真的转化成收入，一目了然。
     * by_currency：主账本固定 CNY，其它币种各自成账（不做汇率换算）。
     */
    function growth_conversion_truth(?array $ledger = null): array {
        $ledger = $ledger ?? growth_conv_read();
        $rank = function (array $rows): array {
            $out = [];
            foreach ($rows as $key => $r) {
                $cnt = (int)($r['count'] ?? 0);
                $rev = (float)($r['revenue'] ?? 0);
                $out[] = ['key' => $key, 'count' => $cnt, 'revenue' => round($rev, 2), 'avg' => $cnt ? round($rev / $cnt, 2) : 0.0];
            }
            usort($out, fn($a, $b) => $b['revenue'] <=> $a['revenue']);
            return $out;
        };
        $byCurrency = ['CNY' => ['total' => $ledger['total'] ?? ['count' => 0, 'revenue' => 0.0]]];
        foreach (glob(DATA_DIR . '/growth/conversions-*.json') ?: [] as $f) {
            $cur = strtoupper((string)preg_replace('/^conversions-|\.json$/', '', basename($f)));
            if ($cur === '') continue;
            $l = growth_conv_read_file($f);
            $byCurrency[$cur] = ['total' => $l['total'] ?? ['count' => 0, 'revenue' => 0.0]];
        }
        return [
            'sources'     => $rank($ledger['sources'] ?? []),
            'segments'    => $rank($ledger['segments'] ?? []),
            'total'       => $ledger['total'] ?? ['count' => 0, 'revenue' => 0.0],
            'updated_at'  => $ledger['updated_at'] ?? '',
            'by_currency' => $byCurrency,
        ];
    }
}

if (!function_exists('growth_signal_conversion')) {
    /**
     * 成交反哺入口（由 flow_handle 旁路调用，或由支付链路直接调用）。
     * $ctx: ['email','member_id','uid','amount','source','segment','label','customer'(可选,已解析的CDP客户),
     *        'order_id'(可选,传入即记成交流水并启用幂等),'currency'(默认 CNY)]
     * 返回小结；任何异常吞掉，返回 ['ok'=>false]，绝不冒泡。
     */
    function growth_signal_conversion(array $ctx): array {
        try {
            $amount   = (float)($ctx['amount'] ?? 0);
            $source   = (string)($ctx['source'] ?? '');
            $segment  = (string)($ctx['segment'] ?? '');
            $orderId  = trim((string)($ctx['order_id'] ?? ''));
            $currency = strtoupper(trim((string)($ctx['currency'] ?? 'CNY'))) ?: 'CNY';

            // 0) 幂等：同一笔订单只记一次
            if ($orderId !== '') {
                $rec = growth_txn_read($orderId);
                if (is_array($rec) && ($rec['status'] ?? '') === 'counted') {
                    return [
                        'ok' => true, 'deduped' => true,
                        'source' => (string)($rec['source'] ?? $source),
                        'segment' => (string)($rec['segment'] ?? $segment),
                        'amount' => (float)($rec['amount'] ?? $amount),
                        'currency' => (string)($rec['currency'] ?? $currency),
                    ];
                }
            }

            // 1) 解析 CDP 客户（优先用调用方已解析的，省一次查询）
            $customer = $ctx['customer'] ?? null;
            if (!$customer && function_exists('cdp_find')) {
                $customer = cdp_find((string)($ctx['email'] ?? ''), (string)($ctx['member_id'] ?? ''), (string)($ctx['uid'] ?? ''));
            }

            if ($customer && !empty($customer['id'])) {
                $cid = (string)$customer['id'];
                // 来源缺省回落到获客渠道
                if ($source === '') $source = (string)($customer['channel'] ?? '');
                // 2) LTV：真金白银（只累加人民币，避免不同币种直接相加）
                if ($currency === 'CNY') {
                    if ($amount > 0 && function_exists('cdp_add_ltv')) cdp_add_ltv($cid, $amount);
                }
                // 3) 结构化成交信号写入 props
                if (function_exists('cdp_set_prop')) {
                    $prev = [];
                    if (function_exists('cdp_get_by_id')) {
                        $c = cdp_get_by_id($cid);
                        $prev = json_decode($c['props'] ?? '{}', true) ?: [];
                    }
                    cdp_set_prop($cid, 'won_count', (int)($prev['won_count'] ?? 0) + 1);
                    if ($currency === 'CNY') {
                        cdp_set_prop($cid, 'won_value_total', round((float)($prev['won_value_total'] ?? 0) + $amount, 2));
                    } else {
                        $k = 'won_value_total_' . $currency;
                        cdp_set_prop($cid, $k, round((float)($prev[$k] ?? 0) + $amount, 2));
                    }
                    if ($source  !== '') cdp_set_prop($cid, 'last_won_source', $source);
                    if ($segment !== '') cdp_set_prop($cid, 'last_won_segment', $segment);
                    cdp_set_prop($cid, 'last_won_at', date('Y-m-d H:i:s'));
                }
                // 4) 成交来源/分群标签 + 计数（回冲时计数归零才摘标签，避免误删其它成交留下的标记）
                $bySrc = is_array($prev['won_by_source'] ?? null) ? $prev['won_by_source'] : [];
                $bySeg = is_array($prev['won_by_segment'] ?? null) ? $prev['won_by_segment'] : [];
                if ($source !== '') {
                    $bySrc[$source] = (int)($bySrc[$source] ?? 0) + 1;
                    if (function_exists('cdp_set_prop')) cdp_set_prop($cid, 'won_by_source', $bySrc);
                    if (function_exists('cdp_add_tag')) cdp_add_tag($cid, '成交来源:' . $source);
                }
                if ($segment !== '') {
                    $bySeg[$segment] = (int)($bySeg[$segment] ?? 0) + 1;
                    if (function_exists('cdp_set_prop')) cdp_set_prop($cid, 'won_by_segment', $bySeg);
                    if (function_exists('cdp_add_tag')) cdp_add_tag($cid, '成交分群:' . $segment);
                }
            }

            // 5) 成交真相账本（即使没有 CDP 客户也记，保证总量真实；按币种分账）
            $file = growth_ledger_file_for($currency);
            $ledger = growth_conv_apply(growth_conv_read_file($file), $source, $segment, $amount);
            growth_conv_write_file($file, $ledger);

            // 6) 成交流水：退款时据此精确回冲
            if ($orderId !== '') {
                growth_txn_write($orderId, [
                    'key'             => $orderId,
                    'email'           => (string)($ctx['email'] ?? ''),
                    'member_id'       => (string)($ctx['member_id'] ?? ''),
                    'uid'             => (string)($ctx['uid'] ?? ''),
                    'amount'          => $amount,
                    'currency'        => $currency,
                    'source'          => $source,
                    'segment'         => $segment,
                    'at'              => date('Y-m-d H:i:s'),
                    'status'          => 'counted',
                    'reversed_amount' => 0.0,
                ]);
            }

            // 7) 写入共享记忆：成交是最该被记住的事实
            try {
                require_once __DIR__ . '/GrowthMemory.php';
                $subj = (string)($ctx['email'] ?? '') ?: (string)($ctx['member_id'] ?? '') ?: (string)($ctx['uid'] ?? '');
                if ($subj !== '') {
                    gmem_remember($subj, '成交 ¥' . number_format($amount, 2) . ($source !== '' ? "（来源：{$source}）" : ''), [
                        'kind' => 'outcome', 'source' => 'conversion',
                        'detail' => ['amount' => $amount, 'currency' => $currency, 'source' => $source, 'segment' => $segment, 'order_id' => $orderId],
                        'dedupe_key' => 'conv:' . md5(($orderId !== '' ? $orderId : $subj . '|' . $amount . '|' . date('Y-m-d H:i'))),
                    ]);
                }
            } catch (\Throwable $e) {}

            return ['ok' => true, 'source' => $source, 'segment' => $segment, 'amount' => $amount, 'currency' => $currency];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}

if (!function_exists('growth_signal_reversal')) {
    /**
     * 退款回冲入口：把一笔已记账的成交按实际退款金额回冲（账本 + CDP LTV/props），幂等。
     *
     * $ctx: ['order_id'(必填), 'amount'(默认退剩余全部), 'currency'(默认取流水里的)]
     * 返回：['ok','amount','currency','full','status'] 或 ['ok'=>true,'skipped'=>'no_record']（从未记账，不虚减）
     *      或 ['ok'=>true,'deduped'=>true]（已全额退完 / 无可退金额）
     * 任何异常吞掉，绝不冒泡（退款本身已经完成）。
     */
    function growth_signal_reversal(array $ctx): array {
        try {
            $orderId = trim((string)($ctx['order_id'] ?? ''));
            if ($orderId === '') return ['ok' => false, 'error' => 'missing_order_id'];

            $rec = growth_txn_read($orderId);
            if (!is_array($rec)) {
                // 兼容上一版 PayFlow 留痕（data/growth/pf-conv/<order>.json）：先补一条流水再回冲
                $legacy = DATA_DIR . '/growth/pf-conv/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $orderId) . '.json';
                if (is_file($legacy)) {
                    $d = json_decode((string)file_get_contents($legacy), true);
                    if (is_array($d)) {
                        $rec = [
                            'key'             => $orderId,
                            'email'           => '',
                            'member_id'       => '',
                            'uid'             => '',
                            'amount'          => (float)($d['amount'] ?? 0),
                            'currency'        => (string)($d['currency'] ?? 'CNY'),
                            'source'          => (string)($d['source'] ?? ''),
                            'segment'         => (string)($d['segment'] ?? ''),
                            'at'              => (string)($d['at'] ?? date('Y-m-d H:i:s')),
                            'status'          => 'counted',
                            'reversed_amount' => 0.0,
                            'migrated_from'   => 'pf-conv',
                        ];
                    }
                }
            }
            if (!is_array($rec)) return ['ok' => true, 'skipped' => 'no_record'];
            // 流水里缺的身份信息用调用方传入的补齐（旧留痕没有邮箱）
            foreach (['email', 'member_id', 'uid'] as $f) {
                if ((string)($rec[$f] ?? '') === '' && isset($ctx[$f])) $rec[$f] = (string)$ctx[$f];
            }
            if (($rec['status'] ?? '') === 'reversed') return ['ok' => true, 'deduped' => true];

            $counted   = (float)($rec['amount'] ?? 0);
            $reversed  = (float)($rec['reversed_amount'] ?? 0);
            $remaining = round(max(0.0, $counted - $reversed), 2);
            $want      = array_key_exists('amount', $ctx) ? (float)$ctx['amount'] : $remaining;
            $amount    = round(min(max(0.0, $want), $remaining), 2);
            $zeroAmount = $counted <= 0.0;   // 0 元成交（赠品 / 全额抵扣）：没有金额可退，但成交次数要能撤
            if ($amount <= 0 && !$zeroAmount) return ['ok' => true, 'deduped' => true];

            $currency = strtoupper(trim((string)($rec['currency'] ?? $ctx['currency'] ?? 'CNY'))) ?: 'CNY';
            $source   = (string)($rec['source'] ?? '');
            $segment  = (string)($rec['segment'] ?? '');
            $newReversed = round($reversed + $amount, 2);
            $full     = $zeroAmount ? true : ($newReversed >= ($counted - 0.005));   // 全额退完才减成交次数
            $dropCount = $full;

            // 1) 账本回冲（按币种分账）
            $file = growth_ledger_file_for($currency);
            $ledger = growth_conv_revert(growth_conv_read_file($file), $source, $segment, $amount, $dropCount);
            growth_conv_write_file($file, $ledger);

            // 2) CDP：LTV 与成交信号回冲
            $customer = null;
            if (function_exists('cdp_find')) {
                $customer = cdp_find((string)($rec['email'] ?? ''), (string)($rec['member_id'] ?? ''), (string)($rec['uid'] ?? ''));
            }
            if ($customer && !empty($customer['id'])) {
                $cid = (string)$customer['id'];
                if ($currency === 'CNY' && function_exists('cdp_add_ltv')) {
                    cdp_add_ltv($cid, -$amount);
                    // LTV 不允许为负（数据不一致时夹到 0）
                    if (class_exists('Database') && function_exists('cdp_get_by_id')) {
                        try {
                            $now = cdp_get_by_id($cid);
                            if ((float)($now['lifetime_value'] ?? 0) < 0) {
                                Database::execute("UPDATE cdp_customers SET lifetime_value = 0 WHERE id = ?", [$cid]);
                            }
                        } catch (\Throwable $e) {}
                    }
                }
                if (function_exists('cdp_set_prop')) {
                    $prev = [];
                    if (function_exists('cdp_get_by_id')) {
                        $c = cdp_get_by_id($cid);
                        $prev = json_decode($c['props'] ?? '{}', true) ?: [];
                    }
                    if ($dropCount) cdp_set_prop($cid, 'won_count', max(0, (int)($prev['won_count'] ?? 0) - 1));

                    // 标签精确回冲：某来源/分群的成交次数归零就摘掉对应标签
                    if ($dropCount) {
                        $bySrc = is_array($prev['won_by_source'] ?? null) ? $prev['won_by_source'] : null;
                        $bySeg = is_array($prev['won_by_segment'] ?? null) ? $prev['won_by_segment'] : null;
                        if ($source !== '' && $bySrc !== null && array_key_exists($source, $bySrc)) {
                            $left = max(0, (int)$bySrc[$source] - 1);
                            if ($left === 0) {
                                unset($bySrc[$source]);
                                if (function_exists('cdp_remove_tag')) cdp_remove_tag($cid, '成交来源:' . $source);
                            } else {
                                $bySrc[$source] = $left;
                            }
                            cdp_set_prop($cid, 'won_by_source', $bySrc);
                        }
                        if ($segment !== '' && $bySeg !== null && array_key_exists($segment, $bySeg)) {
                            $left = max(0, (int)$bySeg[$segment] - 1);
                            if ($left === 0) {
                                unset($bySeg[$segment]);
                                if (function_exists('cdp_remove_tag')) cdp_remove_tag($cid, '成交分群:' . $segment);
                            } else {
                                $bySeg[$segment] = $left;
                            }
                            cdp_set_prop($cid, 'won_by_segment', $bySeg);
                        }
                    }
                    if ($currency === 'CNY') {
                        cdp_set_prop($cid, 'won_value_total', round(max(0.0, (float)($prev['won_value_total'] ?? 0) - $amount), 2));
                    } else {
                        $k = 'won_value_total_' . $currency;
                        cdp_set_prop($cid, $k, round(max(0.0, (float)($prev[$k] ?? 0) - $amount), 2));
                    }
                    cdp_set_prop($cid, 'last_refund_at', date('Y-m-d H:i:s'));
                }
            }

            // 3) 流水状态
            $rec['reversed_amount'] = $newReversed;
            $rec['status']          = $full ? 'reversed' : 'partially_reversed';
            $rec['reversed_at']     = date('Y-m-d H:i:s');
            growth_txn_write($orderId, $rec);

            // 4) 共享记忆：退款同样是该被记住的事实
            try {
                require_once __DIR__ . '/GrowthMemory.php';
                $subj = (string)($rec['email'] ?? '') ?: (string)($rec['member_id'] ?? '') ?: (string)($rec['uid'] ?? '');
                if ($subj !== '') {
                    gmem_remember($subj, '退款 ¥' . number_format($amount, 2) . ($source !== '' ? "（来源：{$source}）" : ''), [
                        'kind' => 'outcome', 'source' => 'refund',
                        'detail' => ['amount' => $amount, 'currency' => $currency, 'order_id' => $orderId, 'full' => $full],
                        'dedupe_key' => 'refund:' . md5($orderId . '|' . $newReversed),
                    ]);
                }
            } catch (\Throwable $e) {}

            return ['ok' => true, 'amount' => $amount, 'currency' => $currency, 'full' => $full, 'status' => $rec['status']];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}
