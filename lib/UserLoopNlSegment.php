<?php
declare(strict_types=1);
/**
 * UserLoopNlSegment —— 自然语言分群解析器 + 多租户/项目隔离守卫（P1-G4）
 *
 * 补齐独立 UserLoop 的自然语言分群器与多租户隔离边界：
 *   1. ul_nl_parse_segment($query): 将中/英文自然语言解析为确定性分群规则 AST（无 AI 时 100% 可用）
 *   2. ul_nl_eval_segment($spec, $tenantId): 结合 tenant_id/project_id 强隔离边界，对真实画像/订单/学籍/评分做实时匹配
 *   3. ul_tenant_scope_filter($rows, $tenantId): 统一的租户行级隔离过滤器
 */

if (!function_exists('ul_nl_parse_segment')) {

    /**
     * 租户/项目级行数据隔离过滤守卫
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    function ul_tenant_scope_filter(array $rows, string $tenantId): array {
        $tid = trim($tenantId);
        if ($tid === '' || $tid === '*') return array_values($rows);
        return array_values(array_filter($rows, static function (array $r) use ($tid): bool {
            $rt = trim((string)($r['tenant_id'] ?? ($r['project_id'] ?? '')));
            return $rt === '' ? ($tid === 'default' || $tid === 'nownexts') : ($rt === $tid);
        }));
    }

    /**
     * 将自然语言分群描述解析为可执行的结构化规则 AST
     * 示例：「近7天活跃但未付费的高流失风险学员」「VIP 已付费且评分大于70」
     *
     * @return array<string,mixed>
     */
    function ul_nl_parse_segment(string $query, string $tenantId = ''): array {
        $raw = trim($query);
        $low = mb_strtolower($raw);
        $conds = [];
        $summary = [];

        // 1) 活跃天数：近 N 天 / last N days
        if (preg_match('/(?:近|最近|过去|last)\s*(\d+)\s*(?:天|日|d|days?)/ui', $raw, $m)) {
            $days = max(1, min(365, (int)$m[1]));
            $conds['active_within_days'] = $days;
            $summary[] = "近 {$days} 天内有活跃记录";
        }

        // 2) 付费状态
        if (preg_match('/未付费|未购买|没买|免费|unpaid|non[- ]?paying|free/ui', $raw)) {
            $conds['has_paid'] = false;
            $summary[] = '尚未付费（非付费权益）';
        } elseif (preg_match('/已付费|付费|买过|成交|paying|paid|customer/ui', $raw)) {
            $conds['has_paid'] = true;
            $summary[] = '已付费客户';
        }

        // 3) 流失风险
        if (preg_match('/高流失|流失风险|at[_ ]?risk|churn/ui', $raw)) {
            $conds['churn_risk'] = 'high';
            $summary[] = '高流失风险（churn_score ≥ 60）';
        }

        // 4) 最低评分 / 意向分
        if (preg_match('/(?:评分|分数|意向分|score)\s*(?:>=|大于等于|超过|大于|>)\s*(\d+)/ui', $raw, $m)) {
            $sc = max(0, min(100, (int)$m[1]));
            $conds['min_score'] = $sc;
            $summary[] = "评分 ≥ {$sc}";
        } elseif (preg_match('/高意向|高分|high[_ ]?intent/ui', $raw)) {
            $conds['min_score'] = 70;
            $summary[] = '高意向评分（≥ 70）';
        }

        // 5) 学员/课程条件
        if (preg_match('/学员|课程|训练营|enrolled|student/ui', $raw)) {
            $conds['is_student'] = true;
            $summary[] = '已入学课程/训练营学员';
        }

        // 6) VIP / 标签关键词
        if (preg_match('/vip|会员|pro/ui', $raw)) {
            $conds['tag_or_level'] = 'vip';
            $summary[] = '带 VIP/Pro 标签或等级';
        }

        // 7) 页面/兴趣关键词（如「访问过课程页」「关注AI出海」）
        if (preg_match('/(?:访问过?|关注|浏览过?)\s*([a-zA-Z0-9\x{4e00}-\x{9fa5}_\/\-]{2,24})/u', $raw, $m)) {
            $kw = trim($m[1], '的了但且和 ');
            if ($kw !== '' && !in_array($kw, ['未付费', '已付费', '高分'], true)) {
                $conds['keyword'] = $kw;
                $summary[] = "兴趣/行为包含「{$kw}」";
            }
        }

        if ($tenantId !== '') {
            $conds['tenant_id'] = trim($tenantId);
            $summary[] = "租户隔离：{$tenantId}";
        }

        return [
            'ok'          => true,
            'query'       => $raw,
            'tenant_id'   => trim($tenantId),
            'conditions'  => $conds,
            'explanation' => $summary ? implode(' 且 ', $summary) : '未命中特定过滤词（匹配当前租户全量已建档用户）',
        ];
    }

    /**
     * 基于自然语言规则 AST 在当前租户隔离范围内实时评估匹配用户
     *
     * @param array<string,mixed> $spec       ul_nl_parse_segment() 返回体
     * @param list<array<string,mixed>>|null $dataset 可选注入数据集（单测或内存画像）
     * @return array<string,mixed>
     */
    function ul_nl_eval_segment(array $spec, ?array $dataset = null): array {
        $conds = (array)($spec['conditions'] ?? []);
        $tenantId = (string)($spec['tenant_id'] ?? ($conds['tenant_id'] ?? ''));

        if ($dataset === null) {
            $dataset = ul_nl_load_candidates();
        }
        $scoped = ul_tenant_scope_filter($dataset, $tenantId);
        $now = time();
        $matched = [];

        foreach ($scoped as $u) {
            if (isset($conds['active_within_days'])) {
                $lastAt = (string)($u['last_seen'] ?? ($u['updated_at'] ?? ''));
                $ts = $lastAt !== '' ? (strtotime($lastAt) ?: 0) : 0;
                if ($ts <= 0 || ($now - $ts) > ((int)$conds['active_within_days'] * 86400)) continue;
            }
            if (array_key_exists('has_paid', $conds)) {
                $paid = !empty($u['has_paid']) || ((float)($u['ltv'] ?? 0) > 0);
                if ($paid !== (bool)$conds['has_paid']) continue;
            }
            if (($conds['churn_risk'] ?? '') === 'high') {
                if ((int)($u['churn_score'] ?? 0) < 60 && ($u['stage'] ?? '') !== 'at_risk') continue;
            }
            if (isset($conds['min_score'])) {
                $sc = max((int)($u['score'] ?? 0), (int)($u['propensity_score'] ?? 0));
                if ($sc < (int)$conds['min_score']) continue;
            }
            if (!empty($conds['is_student']) && empty($u['is_student'])) {
                continue;
            }
            if (!empty($conds['tag_or_level'])) {
                $needle = strtolower((string)$conds['tag_or_level']);
                $hay = strtolower(implode(' ', array_merge([(string)($u['level'] ?? '')], (array)($u['tags'] ?? []))));
                if (!str_contains($hay, $needle) && !str_contains($hay, 'pro')) continue;
            }
            if (!empty($conds['keyword'])) {
                $kw = mb_strtolower((string)$conds['keyword']);
                $blob = mb_strtolower(json_encode($u, JSON_UNESCAPED_UNICODE) ?: '');
                if (!str_contains($blob, $kw)) continue;
            }
            $matched[] = $u;
        }

        return [
            'ok'            => true,
            'tenant_id'     => $tenantId,
            'scoped_total'  => count($scoped),
            'matched_count' => count($matched),
            'explanation'   => (string)($spec['explanation'] ?? ''),
            'conditions'    => $conds,
            'users'         => array_slice($matched, 0, 100),
        ];
    }

    /** 从 OpenFlow 权威表加载候选人视图 */
    function ul_nl_load_candidates(): array {
        $map = [];
        if (function_exists('json_read') && defined('DATA_DIR')) {
            foreach ((array)json_read(DATA_DIR . '/members/index.json') as $m) {
                if (!is_array($m) || empty($m['email'])) continue;
                $em = strtolower((string)$m['email']);
                $map[$em] = [
                    'email'       => $em,
                    'name'        => (string)($m['name'] ?? $em),
                    'level'       => (string)($m['level'] ?? 'free'),
                    'tenant_id'   => (string)($m['tenant_id'] ?? ($m['project_id'] ?? 'default')),
                    'has_paid'    => false,
                    'is_student'  => false,
                    'score'       => 0,
                    'churn_score' => 0,
                    'tags'        => (array)($m['tags'] ?? []),
                    'last_seen'   => (string)($m['updated_at'] ?? ($m['created_at'] ?? '')),
                ];
            }
        }
        if (class_exists('Database')) {
            try {
                foreach (Database::query("SELECT email, active, level, updated_at FROM pf_entitlements") as $e) {
                    $em = strtolower((string)$e['email']);
                    if (!isset($map[$em])) $map[$em] = ['email' => $em, 'name' => $em, 'tenant_id' => 'default', 'tags' => []];
                    $map[$em]['has_paid'] = !empty($e['active']);
                    $map[$em]['level'] = (string)$e['level'];
                    $map[$em]['last_seen'] = (string)$e['updated_at'];
                }
            } catch (\Throwable $e) {}
            try {
                foreach (Database::query("SELECT email, status, updated_at FROM lf_enrollments") as $en) {
                    $em = strtolower((string)$en['email']);
                    if (!isset($map[$em])) $map[$em] = ['email' => $em, 'name' => $em, 'tenant_id' => 'default', 'tags' => []];
                    $map[$em]['is_student'] = ($en['status'] ?? '') !== 'revoked';
                }
            } catch (\Throwable $e) {}
        }
        return array_values($map);
    }
}
