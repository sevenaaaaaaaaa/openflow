<?php
declare(strict_types=1);
/**
 * AbTestStats —— 双比例 z 检验与确定性分流引擎（Batch 1 · UserLoop / OpenFlow / WebsFlow 共用）
 *
 * 提供：
 *   1. ab_normal_cdf()               高精度标准正态分布 CDF（Abramowitz & Stegun 7.1.26）
 *   2. ab_two_proportion_z_test()    双比例 z 检验（z 值、双尾 p 值、95% 差值置信区间、相对提升、最小样本量门禁、胜出结论）
 *   3. ab_assign_variant()           基于 (experiment_id, user_key) 的确定性权重分流
 *   4. SQLite 实验与分配持久化（ul_ab_experiments / ul_ab_assignments）
 */

require_once __DIR__ . '/Database.php';

if (!function_exists('ab_normal_cdf')) {

    /**
     * 标准正态分布累积分布函数 Φ(x)（Abramowitz & Stegun 7.1.26，最大误差 < 7.5e-8）
     */
    function ab_normal_cdf(float $x): float {
        $ax = abs($x);
        $t = 1.0 / (1.0 + 0.2316419 * $ax);
        $d = 0.3989422804014327 * exp(-$ax * $ax / 2.0);
        $p = $d * $t * (0.319381530 + $t * (-0.356563782 + $t * (1.781477937 + $t * (-1.821255978 + $t * 1.330274429))));
        $cdf = $x >= 0.0 ? (1.0 - $p) : $p;
        return max(0.0, min(1.0, $cdf));
    }

    /**
     * 常用置信水平对应的双尾临界 z 值
     */
    function ab_z_critical(float $confidence): float {
        if ($confidence >= 0.99) return 2.5758;
        if ($confidence >= 0.95) return 1.9600;
        if ($confidence >= 0.90) return 1.6449;
        return 1.2816;
    }

    /**
     * 双比例 z 检验（对照组 A vs 实验组 B）
     *
     * @return array{
     *   n_a:int, c_a:int, rate_a:float,
     *   n_b:int, c_b:int, rate_b:float,
     *   diff:float, lift_pct:float|null,
     *   z_score:float|null, p_value:float|null,
     *   confidence:float, ci:array{0:float,1:float}|null,
     *   min_samples:int, samples_ready:bool,
     *   significant:bool, winner:string,
     *   required_sample_per_arm:int|null,
     *   summary:string
     * }
     */
    function ab_two_proportion_z_test(
        int $nA,
        int $cA,
        int $nB,
        int $cB,
        float $confidence = 0.95,
        int $minSamples = 20
    ): array {
        $nA = max(0, $nA);
        $nB = max(0, $nB);
        $cA = max(0, min($nA, $cA));
        $cB = max(0, min($nB, $cB));
        $confidence = max(0.80, min(0.999, $confidence));
        $alpha = 1.0 - $confidence;
        $minSamples = max(1, $minSamples);

        $rateA = $nA > 0 ? ($cA / $nA) : 0.0;
        $rateB = $nB > 0 ? ($cB / $nB) : 0.0;
        $diff = $rateB - $rateA;
        $liftPct = $rateA > 0.0 ? round(($diff / $rateA) * 100.0, 2) : ($rateB > 0.0 ? 100.0 : null);
        $samplesReady = ($nA >= $minSamples && $nB >= $minSamples);

        $z = null;
        $p = null;
        $ci = null;
        $reqPerArm = null;

        if ($nA > 0 && $nB > 0) {
            $pooled = ($cA + $cB) / ($nA + $nB);
            $sePooled = sqrt(max(0.0, $pooled * (1.0 - $pooled) * (1.0 / $nA + 1.0 / $nB)));
            $z = $sePooled > 0.0 ? ($diff / $sePooled) : 0.0;
            $p = max(0.0, min(1.0, 2.0 * (1.0 - ab_normal_cdf(abs($z)))));

            $zCrit = ab_z_critical($confidence);
            $seDiff = sqrt(max(0.0, ($rateA * (1.0 - $rateA) / $nA) + ($rateB * (1.0 - $rateB) / $nB)));
            $ci = [
                round(($diff - $zCrit * $seDiff) * 100.0, 2),
                round(($diff + $zCrit * $seDiff) * 100.0, 2),
            ];

            $effect = abs($diff);
            $pAvg = ($rateA + $rateB) / 2.0;
            if ($effect > 0.0 && $pAvg > 0.0 && $pAvg < 1.0) {
                // power = 0.80 (z_beta = 0.8416)
                $reqPerArm = (int)ceil((($zCrit + 0.8416) ** 2) * 2.0 * $pAvg * (1.0 - $pAvg) / ($effect ** 2));
            }
        }

        $significant = $samplesReady && $p !== null && $p < $alpha;
        if (!$samplesReady) {
            $winner = 'insufficient_data';
            $summary = sprintf('样本不足（当前 A=%d, B=%d，需每组 ≥ %d），暂不判定胜负', $nA, $nB, $minSamples);
        } elseif ($significant) {
            $winner = $rateB > $rateA ? 'B' : 'A';
            $summary = sprintf(
                '方案 %s 统计显著胜出（p=%.4f < %.2f，z=%.3f，相对变化 %s%%）',
                $winner,
                $p,
                $alpha,
                $z ?? 0.0,
                $liftPct === null ? 'N/A' : ($liftPct >= 0 ? '+' . $liftPct : (string)$liftPct)
            );
        } else {
            $winner = 'tie';
            $summary = sprintf('差异尚未达到 %.0f%% 显著性（p=%.4f，z=%.3f），建议继续积累样本', $confidence * 100, $p ?? 1.0, $z ?? 0.0);
        }

        return [
            'n_a'                     => $nA,
            'c_a'                     => $cA,
            'rate_a'                  => round($rateA * 100.0, 2),
            'n_b'                     => $nB,
            'c_b'                     => $cB,
            'rate_b'                  => round($rateB * 100.0, 2),
            'diff'                    => round($diff * 100.0, 2),
            'lift_pct'                => $liftPct,
            'z_score'                 => $z === null ? null : round($z, 4),
            'p_value'                 => $p === null ? null : round($p, 6),
            'confidence'              => $confidence,
            'ci'                      => $ci,
            'min_samples'             => $minSamples,
            'samples_ready'           => $samplesReady,
            'significant'             => $significant,
            'winner'                  => $winner,
            'required_sample_per_arm' => $reqPerArm,
            'summary'                 => $summary,
        ];
    }

    /**
     * 确定性分流：同一 (experiment_id, user_key) 永远落入同一变体
     *
     * @param list<array{id:string,weight?:int,name?:string}> $variants
     * @return array<string,mixed>
     */
    function ab_assign_variant(string $experimentId, string $userKey, array $variants): array {
        if (!$variants) return ['id' => 'A', 'weight' => 100];
        $totalWeight = 0;
        foreach ($variants as $v) {
            $totalWeight += max(1, (int)($v['weight'] ?? 50));
        }
        $hashInt = hexdec(substr(hash('sha256', $experimentId . '::' . $userKey), 0, 8));
        $bucket = (int)($hashInt % $totalWeight);
        $acc = 0;
        foreach ($variants as $v) {
            $acc += max(1, (int)($v['weight'] ?? 50));
            if ($bucket < $acc) return $v;
        }
        return $variants[0];
    }

    /**
     * 确保 UserLoop 实验与分流表存在
     */
    function ul_ab_ensure(): void {
        static $readyConnId = 0;
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec("CREATE TABLE IF NOT EXISTS ul_ab_experiments (
            id          TEXT PRIMARY KEY,
            name        TEXT NOT NULL DEFAULT '',
            channel     TEXT NOT NULL DEFAULT 'web',
            goal_event  TEXT NOT NULL DEFAULT 'conversion',
            min_samples INTEGER NOT NULL DEFAULT 20,
            confidence  REAL NOT NULL DEFAULT 0.95,
            variants    TEXT NOT NULL DEFAULT '[]',
            enabled     INTEGER NOT NULL DEFAULT 1,
            created_at  TEXT NOT NULL DEFAULT '',
            updated_at  TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE TABLE IF NOT EXISTS ul_ab_assignments (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            experiment_id TEXT NOT NULL,
            user_key      TEXT NOT NULL,
            variant       TEXT NOT NULL,
            converted     INTEGER NOT NULL DEFAULT 0,
            assigned_at   TEXT NOT NULL DEFAULT '',
            converted_at  TEXT NOT NULL DEFAULT '',
            UNIQUE(experiment_id, user_key)
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_ul_ab_assign_exp ON ul_ab_assignments(experiment_id, variant)");
        $readyConnId = $cid;
    }

    /**
     * 保存/更新实验定义
     *
     * @param array<string,mixed> $exp
     * @return array<string,mixed>
     */
    function ul_ab_save_experiment(array $exp): array {
        ul_ab_ensure();
        $id = preg_replace('/[^a-z0-9_-]/i', '_', trim((string)($exp['id'] ?? '')));
        if (!is_string($id) || $id === '') {
            $id = 'exp_' . substr(bin2hex(random_bytes(6)), 0, 10);
        }
        $now = date('c');
        $variants = is_array($exp['variants'] ?? null) && $exp['variants']
            ? array_values($exp['variants'])
            : [['id' => 'A', 'name' => '对照组 A', 'weight' => 50], ['id' => 'B', 'name' => '实验组 B', 'weight' => 50]];
        $record = [
            'id'          => $id,
            'name'        => trim((string)($exp['name'] ?? $id)),
            'channel'     => trim((string)($exp['channel'] ?? 'web')),
            'goal_event'  => trim((string)($exp['goal_event'] ?? 'conversion')),
            'min_samples' => max(1, (int)($exp['min_samples'] ?? 20)),
            'confidence'  => max(0.80, min(0.999, (float)($exp['confidence'] ?? 0.95))),
            'variants'    => $variants,
            'enabled'     => !empty($exp['enabled']) ? 1 : 0,
            'created_at'  => (string)($exp['created_at'] ?? $now),
            'updated_at'  => $now,
        ];
        Database::execute(
            "INSERT OR REPLACE INTO ul_ab_experiments (id, name, channel, goal_event, min_samples, confidence, variants, enabled, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?)",
            [
                $record['id'], $record['name'], $record['channel'], $record['goal_event'],
                $record['min_samples'], $record['confidence'],
                json_encode($record['variants'], JSON_UNESCAPED_UNICODE),
                $record['enabled'], $record['created_at'], $record['updated_at'],
            ]
        );
        return $record;
    }

    /**
     * 幂等记录一次用户分流（同实验同用户锁定首次变体）
     */
    function ul_ab_record_assignment(string $experimentId, string $userKey, ?string $forceVariant = null): array {
        ul_ab_ensure();
        $rows = Database::query("SELECT * FROM ul_ab_experiments WHERE id = ? LIMIT 1", [$experimentId]);
        if (!$rows) return ['ok' => false, 'error' => 'experiment_not_found'];
        $exp = $rows[0];
        $variants = json_decode((string)($exp['variants'] ?? '[]'), true);
        if (!is_array($variants) || !$variants) {
            $variants = [['id' => 'A', 'weight' => 50], ['id' => 'B', 'weight' => 50]];
        }

        $existing = Database::query(
            "SELECT variant, converted FROM ul_ab_assignments WHERE experiment_id = ? AND user_key = ? LIMIT 1",
            [$experimentId, $userKey]
        );
        if ($existing) {
            return ['ok' => true, 'experiment_id' => $experimentId, 'user_key' => $userKey, 'variant' => (string)$existing[0]['variant'], 'reused' => true];
        }

        $picked = $forceVariant !== null && $forceVariant !== ''
            ? $forceVariant
            : (string)(ab_assign_variant($experimentId, $userKey, $variants)['id'] ?? 'A');
        Database::execute(
            "INSERT OR IGNORE INTO ul_ab_assignments (experiment_id, user_key, variant, converted, assigned_at) VALUES (?,?,?,0,?)",
            [$experimentId, $userKey, $picked, date('c')]
        );
        return ['ok' => true, 'experiment_id' => $experimentId, 'user_key' => $userKey, 'variant' => $picked, 'reused' => false];
    }

    /**
     * 标记某用户在某实验下已转化（幂等）
     */
    function ul_ab_record_conversion(string $experimentId, string $userKey): bool {
        ul_ab_ensure();
        $conn = Database::conn();
        $st = $conn->prepare("UPDATE ul_ab_assignments SET converted = 1, converted_at = ? WHERE experiment_id = ? AND user_key = ? AND converted = 0");
        $st->execute([date('c'), $experimentId, $userKey]);
        return $st->rowCount() > 0;
    }

    /**
     * 计算指定实验的双比例 z 检验报告
     *
     * @return array<string,mixed>
     */
    function ul_ab_evaluate(string $experimentId): array {
        ul_ab_ensure();
        $rows = Database::query("SELECT * FROM ul_ab_experiments WHERE id = ? LIMIT 1", [$experimentId]);
        if (!$rows) return ['ok' => false, 'error' => 'experiment_not_found'];
        $exp = $rows[0];
        $agg = Database::query(
            "SELECT variant, COUNT(*) AS n, SUM(converted) AS c FROM ul_ab_assignments WHERE experiment_id = ? GROUP BY variant",
            [$experimentId]
        );
        $byVar = [];
        foreach ($agg as $r) {
            $byVar[(string)$r['variant']] = ['n' => (int)$r['n'], 'c' => (int)($r['c'] ?? 0)];
        }
        $nA = $byVar['A']['n'] ?? 0;
        $cA = $byVar['A']['c'] ?? 0;
        $nB = $byVar['B']['n'] ?? 0;
        $cB = $byVar['B']['c'] ?? 0;

        $stats = ab_two_proportion_z_test(
            $nA,
            $cA,
            $nB,
            $cB,
            (float)($exp['confidence'] ?? 0.95),
            (int)($exp['min_samples'] ?? 20)
        );
        return [
            'ok'         => true,
            'experiment' => [
                'id'          => (string)$exp['id'],
                'name'        => (string)$exp['name'],
                'channel'     => (string)$exp['channel'],
                'goal_event'  => (string)$exp['goal_event'],
                'min_samples' => (int)$exp['min_samples'],
                'confidence'  => (float)$exp['confidence'],
                'enabled'     => (bool)$exp['enabled'],
            ],
            'stats'      => $stats,
        ];
    }

    /**
     * 列出全部 UserLoop 实验及实时检验摘要
     *
     * @return list<array<string,mixed>>
     */
    function ul_ab_list_experiments(): array {
        ul_ab_ensure();
        $rows = Database::query("SELECT id FROM ul_ab_experiments ORDER BY updated_at DESC");
        $out = [];
        foreach ($rows as $r) {
            $ev = ul_ab_evaluate((string)$r['id']);
            if (!empty($ev['ok'])) $out[] = $ev;
        }
        return $out;
    }
}
