<?php
declare(strict_types=1);
/**
 * UserLoopInsights —— 增长 Loop 的自动洞察汇总层
 *
 * 职责（只读数据 → 形成可执行的洞察，不直接触达用户）：
 *   1. 读取 CDP 画像结论（CdpInsight）、inFlow 分群（SegmentEngine / cdp/segments.json）
 *      与标签分布，自动形成统一格式的洞察卡片；结果缓存到 data/userloop/insights-store.json，
 *      15 分钟 TTL，可强制刷新。
 *   2. 把洞察结论翻译成「可执行人群 audience + 建议动作 action + 验证目标 goal_event + 窗口」，
 *      供 growth Loop 一键创建。
 *   3. 人群解析器 ulo_audience_resolve()：支持分群 / 标签 / 生命周期 / 沉睡 / 活跃未付费 /
 *      新用户 / 已付费 / 自然语言（委托 UserLoopNlSegment）。
 *   4. AI 一句话建 Loop：ulo_draft_from_text()（无 AI 配置时走确定性规则，线上可用）。
 *
 * 写入方：UserLoopEngine 回验 Loop 后会追加 kind=loop 的反馈洞察到同一 store 的 loop 区。
 */

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/CdpSystem.php';
require_once __DIR__ . '/CdpProfileStore.php';
require_once __DIR__ . '/CdpSync.php';
require_once __DIR__ . '/CdpInsight.php';
require_once __DIR__ . '/SegmentEngine.php';
require_once __DIR__ . '/UserLoopNlSegment.php';
require_once __DIR__ . '/AiCenter.php';

if (!function_exists('ulo_store_file')) {

    function ulo_store_file(): string {
        return DATA_DIR . '/userloop/insights-store.json';
    }

    /** @return array{base:list<array<string,mixed>>,loop:list<array<string,mixed>>,updated_at:int} */
    function ulo_store_read(): array {
        $file = ulo_store_file();
        $data = is_file($file) ? json_read($file) : [];
        return [
            'base'       => array_values((array)($data['base'] ?? [])),
            'loop'       => array_values((array)($data['loop'] ?? [])),
            'updated_at' => (int)($data['updated_at'] ?? 0),
        ];
    }

    /** @param array<string,mixed> $store */
    function ulo_store_write(array $store): void {
        $store['base'] = array_values((array)($store['base'] ?? []));
        $store['loop'] = array_values((array)($store['loop'] ?? []));
        $store['updated_at'] = (int)($store['updated_at'] ?? 0);
        json_write(ulo_store_file(), $store);
    }

    /** 画像上的标签统一成字符串列表（兼容关联数组带元数据 / 纯值数组） */
    function ulo_tag_list(mixed $tags): array {
        $names = [];
        if (!is_array($tags)) return [];
        foreach ($tags as $k => $v) {
            if (is_int($k)) {
                if (is_string($v) && $v !== '') $names[] = $v;
                elseif (is_array($v) && isset($v['name']) && is_string($v['name'])) $names[] = $v['name'];
            } else {
                $k = trim((string)$k);
                if ($k !== '') $names[] = $k;
            }
        }
        return array_values(array_unique($names));
    }

    /** @return array{by_id:array<string,array{email:string,name:string}>,by_email:array<string,array{id:string,name:string}>} */
    function ulo_members_map(): array {
        $byId = [];
        $byEmail = [];
        foreach (json_read(DATA_DIR . '/members/index.json') as $m) {
            if (!is_array($m)) continue;
            $email = strtolower(trim((string)($m['email'] ?? '')));
            $id = (string)($m['id'] ?? '');
            $name = (string)($m['name'] ?? '');
            if ($id !== '') $byId[$id] = ['email' => $email, 'name' => $name];
            if ($email !== '') $byEmail[$email] = ['id' => $id, 'name' => $name];
        }
        return ['by_id' => $byId, 'by_email' => $byEmail];
    }

    /** @return array{by_vid:array<string,array<string,string>>,by_mid:array<string,array<string,string>>,by_id:array<string,array<string,string>>} */
    function ulo_customer_identities(): array {
        $byVid = [];
        $byMid = [];
        $byId = [];
        try {
            cdp_ensure_table();
            foreach (Database::query("SELECT id, visitor_id, member_id, email, name FROM cdp_customers") as $r) {
                $row = [
                    'id'        => (string)($r['id'] ?? ''),
                    'email'     => strtolower(trim((string)($r['email'] ?? ''))),
                    'name'      => (string)($r['name'] ?? ''),
                    'member_id' => (string)($r['member_id'] ?? ''),
                    'visitor_id' => (string)($r['visitor_id'] ?? ''),
                ];
                if ($row['id'] !== '') $byId[$row['id']] = $row;
                if ($row['visitor_id'] !== '' && $row['email'] !== '') $byVid[$row['visitor_id']] = $row;
                if ($row['member_id'] !== '' && $row['email'] !== '') $byMid[$row['member_id']] = $row;
            }
        } catch (\Throwable $e) {
        }
        return ['by_vid' => $byVid, 'by_mid' => $byMid, 'by_id' => $byId];
    }

    /**
     * 画像统一视图：补齐邮箱/姓名/生命周期/消费/标签/最近活跃天数，
     * 并把 properties 的标量摊平到顶层，方便 SegmentEngine 的 field 规则直接匹配。
     *
     * @param array<string,mixed> $profile
     * @param array<string,mixed> $ids
     * @param array<string,mixed> $members
     * @return array<string,mixed>
     */
    function ulo_profile_view(array $profile, string $vid = '', array $ids = [], array $members = []): array {
        $props = (array)($profile['properties'] ?? []);
        $summaries = (array)($profile['summaries'] ?? []);
        $email = strtolower(trim((string)($profile['email'] ?? ($props['email'] ?? ''))));
        $mid = (string)($profile['member_id'] ?? '');
        $name = (string)($profile['name'] ?? ($props['name'] ?? ''));

        $cust = $ids['by_vid'][$vid] ?? null;
        if ($cust === null && $mid !== '' && isset($ids['by_mid'][$mid])) $cust = $ids['by_mid'][$mid];
        if ($cust !== null) {
            if ($email === '' && ($cust['email'] ?? '') !== '') $email = (string)$cust['email'];
            if ($mid === '' && ($cust['member_id'] ?? '') !== '') $mid = (string)$cust['member_id'];
            if ($name === '' && ($cust['name'] ?? '') !== '') $name = (string)$cust['name'];
        }
        if ($email === '' && $mid !== '' && isset($members['by_id'][$mid]['email'])) {
            $email = (string)$members['by_id'][$mid]['email'];
        }
        if ($name === '' && $mid !== '' && isset($members['by_id'][$mid]['name']) && $members['by_id'][$mid]['name'] !== '') {
            $name = (string)$members['by_id'][$mid]['name'];
        }
        if ($name === '' && $email !== '' && isset($members['by_email'][$email]['name']) && $members['by_email'][$email]['name'] !== '') {
            $name = (string)$members['by_email'][$email]['name'];
        }
        if ($name === '') $name = $email !== '' ? strstr($email, '@', true) : $vid;

        $now = time();
        $lastTs = strtotime((string)($profile['last_seen'] ?? '')) ?: 0;
        $firstTs = strtotime((string)($profile['first_seen'] ?? '')) ?: 0;
        $daysLast = $lastTs > 0 ? max(0.0, ($now - $lastTs) / 86400) : 9999.0;
        $daysFirst = $firstTs > 0 ? max(0.0, ($now - $firstTs) / 86400) : 9999.0;

        $stage = strtolower(trim((string)($profile['lifecycle']['stage'] ?? '')));
        if ($stage === '') {
            if ($daysFirst <= 7) $stage = 'new';
            elseif ($daysLast >= 90) $stage = 'churned';
            elseif ($daysLast >= 30) $stage = 'dormant';
            else $stage = 'active';
        }
        $isDormant = $daysLast >= 30 || in_array($stage, ['dormant', 'churned', 'at_risk'], true);

        $purchased = ((int)($summaries['purchase_count'] ?? 0) > 0)
            || ((float)($summaries['purchase_amount_total'] ?? 0) > 0)
            || ((float)($props['total_spent'] ?? 0) > 0);
        $spent = (float)($summaries['purchase_amount_total'] ?? ($props['total_spent'] ?? 0));

        $view = $profile;
        foreach ($props as $k => $v) {
            if (is_string($k) && !array_key_exists($k, $view)) $view[$k] = $v;
        }
        $view['visitor_id'] = $vid !== '' ? $vid : (string)($profile['visitor_id'] ?? '');
        $view['member_id'] = $mid;
        $view['email'] = $email;
        $view['name'] = (string)$name;
        $view['tags_flat'] = ulo_tag_list($profile['tags'] ?? []);
        $view['lifecycle_stage'] = $stage;
        $view['total_spent'] = $spent;
        $view['purchase_count'] = (int)($summaries['purchase_count'] ?? 0);
        $view['purchase_amount_total'] = (float)($summaries['purchase_amount_total'] ?? 0);
        $view['page_views_30d'] = (int)($summaries['page_views_30d'] ?? 0);
        $view['page_views_7d'] = (int)($summaries['page_views_7d'] ?? 0);
        $view['form_submits'] = (int)($summaries['form_submits'] ?? 0);
        $view['sessions_count'] = (int)($summaries['sessions_count'] ?? 0);
        $view['courses_completed'] = (int)($summaries['courses_completed'] ?? 0);
        $view['days_since_last'] = $daysLast;
        $view['last_seen_days'] = $daysLast;
        $view['days_since_first'] = $daysFirst;
        $view['first_seen_days'] = $daysFirst;
        $view['is_purchased'] = $purchased ? 1 : 0;
        $view['is_dormant'] = $isDormant ? 1 : 0;
        return $view;
    }

    /**
     * 所有画像的规范化记录（vid + 原始画像 + 统一视图）
     *
     * @return list<array{vid:string,profile:array<string,mixed>,view:array<string,mixed>}>
     */
    function ulo_profiles_indexed(): array {
        $profiles = CdpSystem::allProfiles();
        if (!$profiles) return [];
        $ids = ulo_customer_identities();
        $members = ulo_members_map();
        $out = [];
        foreach ($profiles as $vid => $p) {
            if (!is_array($p)) continue;
            $vid = (string)$vid;
            $out[] = [
                'vid'     => $vid,
                'profile' => $p,
                'view'    => ulo_profile_view($p, $vid, $ids, $members),
            ];
        }
        return $out;
    }

    /**
     * inFlow 分群清单（SegmentEngine 主源 + 显式配置的 cdp/segments.json 补充）
     *
     * @return list<array<string,mixed>>
     */
    function ulo_segments(): array {
        $out = [];
        try {
            foreach (SegmentEngine::getSegments() as $s) {
                if (!is_array($s) || (string)($s['id'] ?? '') === '') continue;
                $s['_format'] = 'engine';
                $out[(string)$s['id']] = $s;
            }
        } catch (\Throwable $e) {
        }
        try {
            $cdpFile = DATA_DIR . '/cdp/segments.json';
            if (is_file($cdpFile)) {
                foreach (json_read($cdpFile) as $s) {
                    if (!is_array($s) || (string)($s['id'] ?? '') === '') continue;
                    if (isset($out[(string)$s['id']])) continue;
                    $s['_format'] = 'cdp';
                    $out[(string)$s['id']] = $s;
                }
            }
        } catch (\Throwable $e) {
        }
        return array_values($out);
    }

    /** @param array<string,mixed> $seg */
    function ulo_segment_format(array $seg): string {
        $rules = (array)($seg['rules'] ?? []);
        foreach ($rules as $r) {
            if (!is_array($r)) continue;
            if (isset($r['rules']) || ($r['type'] ?? '') !== '') return 'cdp';
            if (isset($r['field'])) return 'engine';
        }
        return ($seg['_format'] ?? '') === 'cdp' ? 'cdp' : 'engine';
    }

    /** 画像某事件发生次数（events 表，uid / 邮箱 / 会员 ID 任一匹配） */
    function ulo_event_count(string $vid, string $email, string $memberId, string $event, int $windowDays = 0): int {
        if ($event === '') return 0;
        $cutoff = $windowDays > 0 ? date('Y-m-d H:i:s', time() - $windowDays * 86400) : '';
        try {
            $conds = ['uid = ?'];
            $args = [$vid];
            if ($email !== '') { $conds[] = 'lower(member_email) = ?'; $args[] = strtolower($email); }
            if ($memberId !== '') { $conds[] = 'member_id = ?'; $args[] = $memberId; }
            $sql = "SELECT COUNT(*) AS n FROM events WHERE event = ? AND (" . implode(' OR ', $conds) . ")";
            array_unshift($args, $event);
            if ($cutoff !== '') { $sql .= " AND created_at >= ?"; $args[] = $cutoff; }
            $rows = Database::query($sql, $args);
            return (int)($rows[0]['n'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** CdpSystem 风格比较运算（与 CdpSystem::compare 对齐） */
    function ulo_compare(mixed $actual, string $operator, mixed $expected): bool {
        switch ($operator) {
            case 'equals': case 'eq': case '==': return $actual == $expected;
            case 'not_equals': case 'ne': case 'neq': return $actual != $expected;
            case 'greater_than': case 'gt': case '>': return $actual > $expected;
            case 'less_than': case 'lt': case '<': return $actual < $expected;
            case 'gte': case '>=': return $actual >= $expected;
            case 'lte': case '<=': return $actual <= $expected;
            case 'contains': return stripos((string)$actual, (string)$expected) !== false;
            case 'starts_with': return stripos((string)$actual, (string)$expected) === 0;
            case 'in': return in_array($actual, (array)$expected);
            case 'not_in': return !in_array($actual, (array)$expected);
            case 'exists': return is_array($actual) ? isset($actual[(string)$expected]) : ($actual !== '' && $actual !== null);
            case 'not_exists': return is_array($actual) ? !isset($actual[(string)$expected]) : ($actual === '' || $actual === null);
            case 'between':
                $exp = is_array($expected) ? array_values($expected) : [];
                return count($exp) === 2 && $actual >= $exp[0] && $actual <= $exp[1];
            case 'regex': return @preg_match('#' . str_replace('#', '\\#', (string)$expected) . '#u', (string)$actual) === 1;
            default: return false;
        }
    }

    /**
     * CdpSystem 类型规则（type=event/summary/last_seen...）单条评估
     *
     * @param array<string,mixed> $rule
     * @param array<string,mixed> $profile
     * @param array<string,mixed> $view
     */
    function ulo_cdp_segment_rule(array $rule, array $profile, array $view, string $vid): bool {
        $type = (string)($rule['type'] ?? '');
        $field = (string)($rule['field'] ?? '');
        $op = (string)($rule['operator'] ?? 'equals');
        $val = $rule['value'] ?? '';
        switch ($type) {
            case 'property':
                $actual = $profile['properties'][$field] ?? ($view[$field] ?? '');
                return ulo_compare($actual, $op, $val);
            case 'event':
                $count = ulo_event_count(
                    $vid,
                    (string)($view['email'] ?? ''),
                    (string)($view['member_id'] ?? ''),
                    (string)($rule['event'] ?? ''),
                    (int)($rule['window'] ?? 0)
                );
                return ulo_compare($count, $op, (int)$val);
            case 'summary':
                $actual = $profile['summaries'][$field] ?? ($profile[$field] ?? 0);
                return ulo_compare($actual, $op, $val);
            case 'lifecycle':
                return ulo_compare((string)($view['lifecycle_stage'] ?? ''), $op, $val);
            case 'tag':
                $tags = (array)($view['tags_flat'] ?? []);
                return isset($tags[$field]) || in_array($field, $tags, true);
            case 'matches':
                $q = (string)$val;
                if ($q === '') return true;
                $hay = ($view['name'] ?? '') . ' ' . ($view['email'] ?? '') . ' ' . $vid . ' ' . implode(' ', (array)($view['tags_flat'] ?? []));
                return stripos((string)$hay, $q) !== false;
            case 'last_seen':
                return ulo_compare((float)($view['days_since_last'] ?? 9999), $op, (int)$val);
            case 'first_seen':
                return ulo_compare((float)($view['days_since_first'] ?? 9999), $op, (int)$val);
            case 'segment':
                return !empty($profile['segment_memberships'][(string)$val]);
            default:
                return false;
        }
    }

    /**
     * @param array<string,mixed> $group
     * @param array<string,mixed> $profile
     * @param array<string,mixed> $view
     */
    function ulo_cdp_segment_match(array $group, array $profile, array $view, string $vid): bool {
        $operator = strtolower((string)($group['operator'] ?? 'and'));
        $isGroup = isset($group['operator']) && isset($group['rules']);
        $rules = $isGroup ? (array)$group['rules'] : (array)$group;
        if ($isGroup) {
            $or = $operator === 'or';
            foreach ($rules as $rule) {
                if (!is_array($rule)) continue;
                $matched = (isset($rule['rules']) || ($rule['type'] ?? '') === 'group')
                    ? ulo_cdp_segment_match($rule, $profile, $view, $vid)
                    : ulo_cdp_segment_rule($rule, $profile, $view, $vid);
                if ($or && $matched) return true;
                if (!$or && !$matched) return false;
            }
            return !$or;
        }
        foreach ($rules as $rule) {
            if (!is_array($rule)) continue;
            $matched = (isset($rule['rules']) || ($rule['type'] ?? '') === 'group')
                ? ulo_cdp_segment_match($rule, $profile, $view, $vid)
                : ulo_cdp_segment_rule($rule, $profile, $view, $vid);
            if (!$matched) return false;
        }
        return true;
    }

    /**
     * @param array<string,mixed> $seg
     * @param array<string,mixed> $view
     * @param array<string,mixed> $profile
     */
    function ulo_segment_match(array $seg, array $view, array $profile, string $vid): bool {
        $rules = (array)($seg['rules'] ?? []);
        if (empty($rules)) return true;
        if (ulo_segment_format($seg) === 'engine') {
            return SegmentEngine::matchSegment(['rules' => $rules, 'operator' => (string)($seg['operator'] ?? 'and')], $view);
        }
        return ulo_cdp_segment_match(['operator' => (string)($seg['operator'] ?? 'and'), 'rules' => $rules], $profile, $view, $vid);
    }

    /** @param list<string> $tags */
    function ulo_has_tag(array $tags, string $tag): bool {
        $needle = mb_strtolower(trim($tag));
        if ($needle === '') return false;
        foreach ($tags as $t) {
            if (mb_strtolower(trim((string)$t)) === $needle) return true;
        }
        return false;
    }

    /**
     * 把画像记录规整为可触达用户结构
     *
     * @param array{vid:string,profile:array<string,mixed>,view:array<string,mixed>} $rec
     * @return array<string,mixed>
     */
    function ulo_user_from_record(array $rec): array {
        $v = $rec['view'];
        $vid = $rec['vid'];
        $email = (string)($v['email'] ?? '');
        $key = $vid !== '' ? $vid : ($email !== '' ? $email : (string)($v['member_id'] ?? ''));
        return [
            'key'             => $key,
            'visitor_id'      => $vid,
            'member_id'       => (string)($v['member_id'] ?? ''),
            'email'           => $email,
            'name'            => (string)($v['name'] ?? ''),
            'tags'            => (array)($v['tags_flat'] ?? []),
            'stage'           => (string)($v['lifecycle_stage'] ?? ''),
            'purchased'       => !empty($v['is_purchased']),
            'dormant'         => !empty($v['is_dormant']),
            'days_since_last' => (float)($v['days_since_last'] ?? 9999),
            'days_since_first' => (float)($v['days_since_first'] ?? 9999),
            'view'            => $v,
            'profile'         => $rec['profile'],
        ];
    }

    /**
     * 解析人群为可触达用户列表
     *
     * 支持 audience.type：all | tag | segment | lifecycle | dormant | active |
     *   active_unpurchased | new | purchased | unpurchased | nl
     *
     * @param array<string,mixed> $aud
     * @return list<array<string,mixed>>
     */
    function ulo_audience_resolve(array $aud, int $limit = 2000): array {
        $limit = max(1, $limit);
        $type = (string)($aud['type'] ?? 'all');

        if ($type === 'nl') {
            $query = trim((string)($aud['query'] ?? ''));
            if ($query === '') return [];
            $spec = ul_nl_parse_segment($query);
            $res = ul_nl_eval_segment($spec);
            $byEmail = [];
            foreach (ulo_profiles_indexed() as $rec) {
                $em = strtolower(trim((string)($rec['view']['email'] ?? '')));
                if ($em !== '' && !isset($byEmail[$em])) $byEmail[$em] = $rec;
            }
            $users = [];
            foreach ((array)($res['users'] ?? []) as $u) {
                if (!is_array($u)) continue;
                $email = strtolower(trim((string)($u['email'] ?? '')));
                if ($email === '') continue;
                if (isset($byEmail[$email])) {
                    // 命中画像时复用画像用户结构（visitor_id 去重键 + 标签可写回画像）
                    $mapped = ulo_user_from_record($byEmail[$email]);
                    if ((string)($mapped['email'] ?? '') === '') $mapped['email'] = $email;
                    $users[] = $mapped;
                } else {
                    $users[] = [
                        'key'             => $email,
                        'visitor_id'      => '',
                        'member_id'       => '',
                        'email'           => $email,
                        'name'            => (string)($u['name'] ?? $email),
                        'tags'            => (array)($u['tags'] ?? []),
                        'stage'           => (string)($u['stage'] ?? ''),
                        'purchased'       => !empty($u['has_paid']),
                        'dormant'         => false,
                        'days_since_last' => 9999.0,
                        'days_since_first' => 9999.0,
                        'view'            => $u,
                        'profile'         => [],
                    ];
                }
                if (count($users) >= $limit) break;
            }
            return $users;
        }

        $seg = null;
        if ($type === 'segment') {
            $sid = (string)($aud['id'] ?? '');
            foreach (ulo_segments() as $s) {
                if ((string)($s['id'] ?? '') === $sid) { $seg = $s; break; }
            }
            if ($seg === null) return [];
        }

        $records = ulo_profiles_indexed();
        $users = [];
        $days = max(1, (int)($aud['days'] ?? 30));
        $stageNeedle = mb_strtolower(trim((string)($aud['stage'] ?? '')));
        $tag = (string)($aud['tag'] ?? '');

        foreach ($records as $rec) {
            $v = $rec['view'];
            $ok = false;
            switch ($type) {
                case 'all':
                    $ok = true;
                    break;
                case 'tag':
                    $ok = ulo_has_tag((array)($v['tags_flat'] ?? []), $tag);
                    break;
                case 'segment':
                    $ok = $seg !== null && ulo_segment_match($seg, $v, $rec['profile'], $rec['vid']);
                    break;
                case 'lifecycle':
                    $ok = mb_strtolower((string)($v['lifecycle_stage'] ?? '')) === $stageNeedle;
                    break;
                case 'dormant':
                    $ok = ((float)($v['days_since_last'] ?? 9999) >= $days)
                        || in_array(mb_strtolower((string)($v['lifecycle_stage'] ?? '')), ['dormant', 'churned', 'at_risk'], true);
                    break;
                case 'active':
                    $ok = (float)($v['days_since_last'] ?? 9999) <= $days;
                    break;
                case 'active_unpurchased':
                    $ok = (float)($v['days_since_last'] ?? 9999) <= $days && empty($v['is_purchased']);
                    break;
                case 'new':
                    $ok = (float)($v['days_since_first'] ?? 9999) <= $days;
                    break;
                case 'purchased':
                    $ok = !empty($v['is_purchased']);
                    break;
                case 'unpurchased':
                    $ok = empty($v['is_purchased']);
                    break;
            }
            if ($ok) {
                $users[] = ulo_user_from_record($rec);
                if (count($users) >= $limit) break;
            }
        }
        return $users;
    }

    /** @param array<string,mixed> $aud */
    function ulo_audience_label(array $aud): string {
        $type = (string)($aud['type'] ?? 'all');
        $days = max(1, (int)($aud['days'] ?? 30));
        switch ($type) {
            case 'tag':
                return '标签「' . (string)($aud['tag'] ?? '') . '」';
            case 'segment':
                $name = trim((string)($aud['name'] ?? ''));
                if ($name === '') {
                    foreach (ulo_segments() as $s) {
                        if ((string)($s['id'] ?? '') === (string)($aud['id'] ?? '')) {
                            $name = trim((string)($s['name'] ?? ''));
                            break;
                        }
                    }
                }
                return '分群「' . ($name !== '' ? $name : (string)($aud['id'] ?? '')) . '」';
            case 'lifecycle':
                $map = ['new' => '新用户', 'active' => '活跃用户', 'dormant' => '沉睡用户', 'at_risk' => '流失风险用户', 'churned' => '流失用户'];
                $stage = (string)($aud['stage'] ?? '');
                return '生命周期：' . ($map[$stage] ?? $stage);
            case 'dormant':
                return '沉睡 ≥' . $days . ' 天';
            case 'active':
                return '近 ' . $days . ' 天活跃';
            case 'active_unpurchased':
                return '近 ' . $days . ' 天活跃但未付费';
            case 'new':
                return '近 ' . $days . ' 天新用户';
            case 'purchased':
                return '已付费用户';
            case 'unpurchased':
                return '未付费用户';
            case 'nl':
                return '自然语言：' . (string)($aud['query'] ?? '');
            case 'all':
            default:
                return '全部已建档用户';
        }
    }

    /** @param array<string,mixed> $action */
    function ulo_action_label(array $action): string {
        $type = (string)($action['type'] ?? '');
        switch ($type) {
            case 'send_email':
                $s = trim((string)($action['subject'] ?? ''));
                return '发邮件' . ($s !== '' ? '「' . mb_substr($s, 0, 18) . '」' : '');
            case 'send_coupon':
                $kind = (string)($action['kind'] ?? 'percent');
                $val = (float)($action['value'] ?? 0);
                return '发优惠券（' . ($kind === 'fixed' ? '立减 ¥' . rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.') : rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.') . '%') . '）';
            case 'add_tag':
                return '打标签 #' . (string)($action['tag'] ?? '');
            case 'notify':
                return '通知管理员';
            default:
                return $type !== '' ? $type : '未配置动作';
        }
    }

    function ulo_goal_label(string $goal): string {
        $map = [
            'purchase'    => '成交（付费订单）',
            'form_submit' => '表单提交',
            'activation'  => '激活',
            'page_view'   => '访问回访',
            'signup'      => '注册',
        ];
        return $map[$goal] ?? $goal;
    }

    /**
     * 构造统一洞察卡片
     *
     * @param list<array{label:string,value:string}> $evidence
     * @param array<string,mixed> $audience
     * @param array<string,mixed> $action
     * @return array<string,mixed>
     */
    function ulo_make_insight(
        string $id,
        string $kind,
        string $source,
        string $severity,
        string $title,
        string $conclusion,
        array $evidence,
        array $audience,
        array $action,
        string $goalEvent,
        int $windowDays,
        ?int $now = null
    ): array {
        return [
            'id'              => $id,
            'kind'            => $kind,
            'origin'          => 'base',
            'source'          => $source,
            'severity'        => $severity,
            'title'           => $title,
            'conclusion'      => $conclusion,
            'evidence'        => array_values($evidence),
            'audience'        => $audience,
            'audience_label'  => ulo_audience_label($audience),
            'action'          => $action,
            'action_label'    => ulo_action_label($action),
            'goal_event'      => $goalEvent,
            'goal_label'      => ulo_goal_label($goalEvent),
            'window_days'     => max(1, min(90, $windowDays)),
            'updated_at'      => date('Y-m-d H:i:s', $now ?? time()),
        ];
    }

    /** 按文字语义推断人群（给 CDP 自然语言结论配可执行人群） */
    function ulo_infer_audience_from_text(string $text): array {
        if (preg_match('/高价值|已付费|已购|付费用户|复购|核心用户/u', $text)) return ['type' => 'purchased'];
        if (preg_match('/沉睡|流失|召回|留存|静默|不活跃/u', $text)) return ['type' => 'dormant', 'days' => 30];
        if (preg_match('/新增用户|新用户|注册增长/u', $text)) return ['type' => 'new', 'days' => 7];
        if (preg_match('/活跃.{0,6}未付费|未转化|未付费|潜客/u', $text)) return ['type' => 'active_unpurchased', 'days' => 14];
        if (preg_match('/活跃|访问/u', $text)) return ['type' => 'active', 'days' => 14];
        return ['type' => 'all'];
    }

    /** 按文字语义推断验证目标 */
    function ulo_infer_goal_from_text(string $text): string {
        if (preg_match('/表单|留资|报名|预约|submissions?|form/iu', $text)) return 'form_submit';
        if (preg_match('/激活|首启|activation/iu', $text)) return 'activation';
        if (preg_match('/注册|signup|register/iu', $text)) return 'signup';
        // 明确的结果词优先于人群/状态词（如「给沉睡用户发券，7 天内看成交」目标是成交而非唤醒）
        if (preg_match('/成交|下单|订单|营收|收入|复购|转化|购买|purchase|order/iu', $text)) return 'purchase';
        if (preg_match('/留存|回访|唤醒|召回|沉睡|访问|活跃|流失|page[_ ]?view/iu', $text)) return 'page_view';
        return 'purchase';
    }

    /** 按文字语义推断建议动作 */
    function ulo_suggest_action_from_text(string $text): array {
        $isRecall = (bool)preg_match('/沉睡|召回|流失|留存/u', $text);
        $isUnpaid = (bool)preg_match('/未付费|未转化|潜客|首次|首单|新用户/u', $text);
        if ($isRecall || $isUnpaid) {
            return [
                'type'    => 'send_coupon',
                'kind'    => 'percent',
                'value'   => 10.0,
                'subject' => $isRecall ? '老友回归礼：专属优惠已到账' : '你的首单专属优惠已到账',
                'body'    => "你好 {name}，\n\n我们注意到你的近况，给你留了一张专属优惠券，下单时使用即可自动抵扣。\n\n回复这封邮件，有任何问题都可以直接找我。",
            ];
        }
        if (preg_match('/复购|已付费|已购|高价值/u', $text)) {
            return [
                'type'    => 'send_email',
                'subject' => '为你准备的进阶建议',
                'body'    => "你好 {name}，\n\n基于你之前的购买与浏览，我们整理了一份更进一步的建议与内容清单，希望对你有帮助。\n\n回复这封邮件告诉我你最关心什么。",
            ];
        }
        return [
            'type'    => 'send_email',
            'subject' => '来自 OpenFlow 的一条新建议',
            'body'    => "你好 {name}，\n\n根据最近的数据洞察，我们为你准备了一条新建议，详情可以点开查看。\n\n回复这封邮件，我们可以继续聊。",
        ];
    }

    /**
     * 从 CDP 画像 / inFlow 分群 / 标签自动计算基础洞察（不读缓存）
     *
     * @return list<array<string,mixed>>
     */
    function ulo_compute_base_insights(): array {
        $records = ulo_profiles_indexed();
        if (!$records) return [];
        $now = time();
        $total = count($records);

        $paidCount = 0;
        $paidRev = 0.0;
        $dormantCount = 0;
        $activeUnpaid = 0;
        $new7 = 0;
        $tagStats = [];
        $tagMap = [];

        foreach ($records as $rec) {
            $v = $rec['view'];
            $isPaid = !empty($v['is_purchased']);
            $isDorm = !empty($v['is_dormant']);
            $rev = (float)($v['total_spent'] ?? 0);
            if ($isPaid) { $paidCount++; $paidRev += $rev; }
            if ($isDorm) $dormantCount++;
            if ((float)($v['days_since_last'] ?? 9999) <= 14 && !$isPaid) $activeUnpaid++;
            if ((float)($v['days_since_first'] ?? 9999) <= 7) $new7++;
            foreach ((array)($v['tags_flat'] ?? []) as $tag) {
                $tag = trim((string)$tag);
                if ($tag === '') continue;
                if (!isset($tagStats[$tag])) $tagStats[$tag] = ['count' => 0, 'paid' => 0, 'revenue' => 0.0, 'dormant' => 0];
                $tagStats[$tag]['count']++;
                if ($isPaid) {
                    $tagStats[$tag]['paid']++;
                    $tagStats[$tag]['revenue'] += $rev;
                }
                if ($isDorm) $tagStats[$tag]['dormant']++;
                $tagMap[$tag] = $tagStats[$tag];
            }
        }

        $insights = [];

        // ── 1. CDP 结论（CdpInsight：AI 优先 / 规则兜底，自带 1h 缓存）──
        try {
            $cdp = CdpInsight::generate(30);
            $items = [];
            foreach ((array)($cdp['insights'] ?? []) as $it) {
                if (is_array($it)) $items[] = ['sev' => 'medium', 'data' => $it];
            }
            foreach ((array)($cdp['anomalies'] ?? []) as $it) {
                if (!is_array($it)) continue;
                $sev = (string)($it['severity'] ?? '') === 'high' ? 'high' : 'medium';
                $items[] = ['sev' => $sev, 'data' => $it];
            }
            $added = 0;
            foreach ($items as $w) {
                if ($added >= 4) break;
                $d = $w['data'];
                $title = trim((string)($d['title'] ?? ''));
                $detail = trim((string)($d['detail'] ?? ''));
                if ($title === '' || mb_strpos($title, '数据运行平稳') !== false) continue;
                $text = $title . ' ' . $detail;
                $evidence = [];
                if (!empty($d['metric'])) $evidence[] = ['label' => '指标', 'value' => (string)$d['metric']];
                if (!empty($d['confidence'])) $evidence[] = ['label' => '置信度', 'value' => (string)$d['confidence']];
                $insights[] = ulo_make_insight(
                    'cdp:' . substr(hash('sha256', $title . '|' . $detail), 0, 10),
                    'cdp',
                    'CDP 结论',
                    (string)$w['sev'],
                    $title,
                    $detail !== '' ? $detail : $title,
                    $evidence,
                    ulo_infer_audience_from_text($text),
                    ulo_suggest_action_from_text($text),
                    ulo_infer_goal_from_text($text),
                    7,
                    $now
                );
                $added++;
            }
        } catch (\Throwable $e) {
        }

        // ── 2. 结构化生命周期结论（CDP 画像的直接可执行结论）──
        if ($dormantCount > 0) {
            $pct = round($dormantCount / max(1, $total) * 100, 1);
            $insights[] = ulo_make_insight(
                'cdp:lifecycle_dormant',
                'cdp',
                'CDP 生命周期',
                $dormantCount >= 3 ? 'high' : 'medium',
                '沉睡用户可召回：' . $dormantCount . ' 人',
                "共 {$dormantCount} 位用户已沉睡（≥30 天未活跃或处于流失风险），占已建档用户的 {$pct}%。其中包含已付费老客——先召回他们，再谈拉新。",
                [
                    ['label' => '沉睡人数', 'value' => $dormantCount . ' 人'],
                    ['label' => '占比', 'value' => $pct . '%'],
                    ['label' => '已建档', 'value' => $total . ' 人'],
                ],
                ['type' => 'dormant', 'days' => 30],
                [
                    'type'    => 'send_email',
                    'subject' => '好久不见，给你准备了一份回归礼',
                    'body'    => "你好 {name}，\n\n有一阵子没见你了。我们整理了一份新的内容与工具清单，回来看看有没有现在用得上的。\n\n回复这封邮件告诉我你最近在忙什么，我会认真看。",
                ],
                'page_view',
                7,
                $now
            );
        }

        if ($activeUnpaid > 0) {
            $insights[] = ulo_make_insight(
                'cdp:active_unpurchased',
                'cdp',
                'CDP 画像',
                $activeUnpaid >= 3 ? 'high' : 'medium',
                '近 14 天活跃但未付费：' . $activeUnpaid . ' 人',
                "这 {$activeUnpaid} 位用户最近仍在访问，却尚未成交。与其继续发内容，不如给一个低门槛首单激励，把兴趣推成订单。",
                [
                    ['label' => '活跃未付费', 'value' => $activeUnpaid . ' 人'],
                    ['label' => '窗口', 'value' => '近 14 天'],
                    ['label' => '已付费', 'value' => $paidCount . ' 人 / ¥' . number_format($paidRev, 0)],
                ],
                ['type' => 'active_unpurchased', 'days' => 14],
                [
                    'type'    => 'send_coupon',
                    'kind'    => 'percent',
                    'value'   => 10.0,
                    'subject' => '你的首单专属优惠已到账',
                    'body'    => "你好 {name}，\n\n看到你最近来过，给你留了一张首单优惠，下单时使用即可自动抵扣。\n\n回复这封邮件，有需要随时找我。",
                ],
                'purchase',
                7,
                $now
            );
        }

        if ($new7 > 0) {
            $insights[] = ulo_make_insight(
                'cdp:new_users_7d',
                'cdp',
                'CDP 画像',
                $new7 >= 3 ? 'medium' : 'low',
                '近 7 天新增 ' . $new7 . ' 位用户',
                "新增用户还没有形成稳定认知：第一轮先建立联系（欢迎 + 引导访问核心页面），验证他们是否回访。",
                [
                    ['label' => '新增人数', 'value' => $new7 . ' 人'],
                    ['label' => '窗口', 'value' => '近 7 天'],
                ],
                ['type' => 'new', 'days' => 7],
                [
                    'type'    => 'send_email',
                    'subject' => '欢迎加入，先看这三件事',
                    'body'    => "你好 {name}，\n\n欢迎加入！先花两分钟看看我们最受欢迎的内容和使用方式，有任何问题直接回复这封邮件。",
                ],
                'page_view',
                7,
                $now
            );
        }

        // ── 3. inFlow 标签洞察（自动聚合每个标签的特征结论）──
        uasort($tagStats, static function (array $a, array $b): int {
            return $b['count'] <=> $a['count'];
        });
        $tagIdx = 0;
        foreach ($tagStats as $tag => $st) {
            if ($tagIdx++ >= 12) break;
            $tag = (string)$tag;
            $count = (int)$st['count'];
            $paid = (int)$st['paid'];
            $rev = (float)$st['revenue'];
            $dorm = (int)$st['dormant'];
            $unpaid = max(0, $count - $paid);
            $pct = round($count / max(1, $total) * 100, 1);
            $conclusion = "标签「{$tag}」覆盖 {$count} 人（占已建档 {$pct}%）：{$paid} 人已付费、累计贡献 ¥" . number_format($rev, 0) . "；{$dorm} 人沉睡 ≥30 天，{$unpaid} 人尚未付费。";
            $severity = ($count >= 2 && ($dorm >= max(1, (int)ceil($count / 2)) || $paid === 0)) ? 'high' : ($count >= 2 ? 'medium' : 'low');

            if ($paid === 0) {
                $action = [
                    'type'    => 'send_coupon',
                    'kind'    => 'percent',
                    'value'   => 10.0,
                    'subject' => '「' . $tag . '」专属首单优惠',
                    'body'    => "你好 {name}，\n\n看到你关注「{$tag}」，给你留了一张专属首单优惠，下单时使用即可自动抵扣。",
                ];
            } elseif ($dorm > 0) {
                $action = [
                    'type'    => 'send_coupon',
                    'kind'    => 'percent',
                    'value'   => 15.0,
                    'subject' => '老客回归礼：' . $tag . ' 专属优惠',
                    'body'    => "你好 {name}，\n\n好久不见，给你准备了一张「{$tag}」老客回归优惠券，下单时使用即可自动抵扣。",
                ];
            } else {
                $action = [
                    'type'    => 'send_email',
                    'subject' => '基于「' . $tag . '」的进阶推荐',
                    'body'    => "你好 {name}，\n\n基于你在「{$tag}」上的特征，我们为你整理了一份进阶内容与建议，希望对你有帮助。",
                ];
            }
            $insights[] = ulo_make_insight(
                'tag:' . substr(hash('sha256', $tag), 0, 10),
                'tag',
                'inFlow · 标签',
                $severity,
                '标签「' . $tag . '」：' . $count . ' 人，' . $paid . ' 人已付费',
                $conclusion,
                [
                    ['label' => '覆盖', 'value' => $count . ' 人'],
                    ['label' => '已付费', 'value' => $paid . ' 人'],
                    ['label' => '累计营收', 'value' => '¥' . number_format($rev, 0)],
                    ['label' => '沉睡', 'value' => $dorm . ' 人'],
                ],
                ['type' => 'tag', 'tag' => $tag],
                $action,
                'purchase',
                7,
                $now
            );
        }

        // ── 4. inFlow 分群洞察（粉群特征结论自动进入 UserLoop）──
        $segIdx = 0;
        foreach (ulo_segments() as $seg) {
            if ($segIdx++ >= 12) break;
            $sid = (string)($seg['id'] ?? '');
            $sname = trim((string)($seg['name'] ?? $sid));
            if ($sid === '' || $sname === '') continue;
            $format = ulo_segment_format($seg);
            $members = 0;
            $mPaid = 0;
            $mRev = 0.0;
            $mDorm = 0;
            foreach ($records as $rec) {
                $profile = $rec['profile'];
                if ($format === 'cdp') {
                    $segRules = (array)($seg['rules'] ?? []);
                    $matched = $segRules !== []
                        ? ulo_segment_match($seg, $rec['view'], $profile, $rec['vid'])
                        : !empty($profile['segment_memberships'][$sid]);
                } else {
                    $matched = ulo_segment_match($seg, $rec['view'], $profile, $rec['vid']);
                }
                if (!$matched) continue;
                $members++;
                if (!empty($rec['view']['is_purchased'])) {
                    $mPaid++;
                    $mRev += (float)($rec['view']['total_spent'] ?? 0);
                }
                if (!empty($rec['view']['is_dormant'])) $mDorm++;
            }
            $pct = round($members / max(1, $total) * 100, 1);
            $audience = ['type' => 'segment', 'id' => $sid, 'name' => $sname];
            if ($members === 0) {
                $insights[] = ulo_make_insight(
                    'segment:' . substr(hash('sha256', $sid), 0, 10),
                    'segment',
                    'inFlow · 分群',
                    'low',
                    '分群「' . $sname . '」当前 0 人',
                    "分群「{$sname}」当前没有匹配到用户：规则可能过窄，或数据尚未流入。先检查规则或等新数据进来再建 Loop。",
                    [
                        ['label' => '当前人数', 'value' => '0 人'],
                        ['label' => '已建档', 'value' => $total . ' 人'],
                    ],
                    $audience,
                    [
                        'type'  => 'notify',
                        'title' => '分群「' . $sname . '」当前无人可触达',
                        'body'  => '该分群规则当前匹配 0 人，请到 inFlow 人群检查规则或等待新数据流入。',
                    ],
                    'purchase',
                    7,
                    $now
                );
                continue;
            }
            $mUnpaid = max(0, $members - $mPaid);
            $conclusion = "分群「{$sname}」当前 {$members} 人（占已建档 {$pct}%）：{$mPaid} 人已付费、累计贡献 ¥" . number_format($mRev, 0) . "；{$mDorm} 人沉睡 ≥30 天，{$mUnpaid} 人尚未付费。";
            $severity = ($members >= 2 && ($mDorm > 0 || $mPaid === 0)) ? 'high' : 'medium';
            if ($mPaid === 0) {
                $action = [
                    'type'    => 'send_coupon',
                    'kind'    => 'percent',
                    'value'   => 10.0,
                    'subject' => '「' . $sname . '」专属首单优惠',
                    'body'    => "你好 {name}，\n\n你所在的「{$sname}」有一份专属首单优惠，下单时使用即可自动抵扣。",
                ];
            } elseif ($mDorm >= max(1, (int)ceil($members / 2))) {
                $action = [
                    'type'    => 'send_coupon',
                    'kind'    => 'percent',
                    'value'   => 15.0,
                    'subject' => '「' . $sname . '」老客回归礼',
                    'body'    => "你好 {name}，\n\n好久不见，给你准备了一张「{$sname}」专属回归优惠券，下单时使用即可自动抵扣。",
                ];
            } else {
                $action = [
                    'type'    => 'send_email',
                    'subject' => '「' . $sname . '」专属建议',
                    'body'    => "你好 {name}，\n\n基于你所在「{$sname}」的特征，我们为你准备了一份专属内容与建议。",
                ];
            }
            $insights[] = ulo_make_insight(
                'segment:' . substr(hash('sha256', $sid), 0, 10),
                'segment',
                'inFlow · 分群',
                $severity,
                '分群「' . $sname . '」：' . $members . ' 人，' . $mPaid . ' 人已付费',
                $conclusion,
                [
                    ['label' => '当前人数', 'value' => $members . ' 人'],
                    ['label' => '已付费', 'value' => $mPaid . ' 人'],
                    ['label' => '累计营收', 'value' => '¥' . number_format($mRev, 0)],
                    ['label' => '沉睡', 'value' => $mDorm . ' 人'],
                ],
                $audience,
                $action,
                'purchase',
                7,
                $now
            );
        }

        // 按严重程度稳定排序（high → medium → low）
        $weight = ['high' => 3, 'medium' => 2, 'low' => 1];
        usort($insights, static function (array $a, array $b) use ($weight): int {
            return ($weight[(string)$b['severity']] ?? 0) <=> ($weight[(string)$a['severity']] ?? 0);
        });
        return $insights;
    }

    /**
     * 刷新基础洞察（带 TTL 缓存），保留 loop 回验洞察
     *
     * @return list<array<string,mixed>>
     */
    function ulo_insights_refresh(bool $force = false, int $ttl = 900): array {
        $store = ulo_store_read();
        $updated = (int)$store['updated_at'];
        $hasBase = array_key_exists('has_base', $store) ? !empty($store['has_base']) : ($updated > 0);
        if (!$force && $hasBase && $updated > 0 && (time() - $updated) < $ttl) {
            return $store['base'];
        }
        // 基础结论为空时缩短 TTL，等新数据流入后尽快重新汇总
        $fresh = ulo_compute_base_insights();
        $effectiveTtl = empty($fresh) ? min($ttl, 60) : $ttl;
        $store['base'] = $fresh;
        $store['updated_at'] = time() - max(0, $ttl - $effectiveTtl);
        $store['has_base'] = true;
        ulo_store_write($store);
        return $fresh;
    }

    /** 标记基础洞察缓存过期（画像/标签变更后下一次读取自动重算） */
    function ulo_insights_invalidate(): void {
        $store = ulo_store_read();
        $store['updated_at'] = 0;
        ulo_store_write($store);
    }

    /**
     * 合并所有洞察：Loop 回验反馈在前，基础洞察在后
     *
     * @return list<array<string,mixed>>
     */
    function ulo_insights_all(bool $includeLoop = true, bool $refreshIfStale = true): array {
        if ($refreshIfStale) {
            ulo_insights_refresh(false);
        }
        $store = ulo_store_read();
        $loop = $includeLoop ? $store['loop'] : [];
        $base = $store['base'];
        // loop 反馈按时间倒序（新经验优先）
        $loop = array_reverse(array_values($loop));
        return array_merge($loop, array_values($base));
    }

    /** 按 id 取洞察（未命中时可强制刷新一次） */
    function ulo_insight_by_id(string $id, bool $forceRefresh = false): ?array {
        if ($id === '') return null;
        if ($forceRefresh) ulo_insights_refresh(true);
        foreach (ulo_insights_all(true, false) as $ins) {
            if ((string)($ins['id'] ?? '') === $id) return $ins;
        }
        if (!$forceRefresh) {
            ulo_insights_refresh(true);
            foreach (ulo_insights_all(true, false) as $ins) {
                if ((string)($ins['id'] ?? '') === $id) return $ins;
            }
        }
        return null;
    }

    /**
     * 写入一条 Loop 回验反馈洞察（由 UserLoopEngine 调用）
     *
     * @param array<string,mixed> $insight
     */
    function ulo_feedback_upsert(array $insight): void {
        $store = ulo_store_read();
        $id = (string)($insight['id'] ?? '');
        $loop = [];
        foreach ($store['loop'] as $old) {
            if ((string)($old['id'] ?? '') === $id) continue;
            $loop[] = $old;
        }
        $insight['origin'] = 'loop';
        $loop[] = $insight;
        // 只保留最近 50 条回验反馈
        $store['loop'] = array_slice($loop, -50);
        ulo_store_write($store);
    }

    /**
     * 一句话生成 Loop 草稿（AI 优先，无配置时走确定性规则）
     *
     * @return array{ok:bool,draft?:array<string,mixed>,explanation?:string,error?:string}
     */
    function ulo_draft_from_text(string $text, string $operator = 'admin'): array {
        $raw = trim($text);
        if ($raw === '') return ['ok' => false, 'error' => '请先输入一句你想做的事'];
        $compact = preg_replace('/\s+/u', ' ', $raw) ?? $raw;
        $draft = [
            'name'        => mb_substr($compact, 0, 28),
            'audience'    => [],
            'action'      => [],
            'goal_event'  => 'purchase',
            'window_days' => 7,
            'explanation' => '',
            'source'      => 'rules',
        ];
        if (preg_match('/(\d+)\s*(?:天|日)内/u', $raw, $m)) {
            $draft['window_days'] = max(1, min(90, (int)$m[1]));
        }
        $goal = ulo_infer_goal_from_text($raw);
        $draft['goal_event'] = $goal;

        // 先看现有洞察里有没有用户直接点名的标签/分群
        $insights = ulo_insights_all(true, true);
        $aud = null;
        foreach ($insights as $ins) {
            if (!in_array((string)($ins['kind'] ?? ''), ['tag', 'segment'], true)) continue;
            $a = (array)($ins['audience'] ?? []);
            $name = (string)($a['tag'] ?? ($a['name'] ?? ($a['id'] ?? '')));
            if ($name !== '' && mb_stripos($raw, $name) !== false) {
                if ($aud === null || mb_strlen($name) > mb_strlen((string)($aud['tag'] ?? ($aud['name'] ?? ($aud['id'] ?? ''))))) {
                    $aud = $a;
                }
            }
        }
        if ($aud === null) {
            if (preg_match('/沉睡|流失|召回|静默|不活跃/u', $raw)) {
                $days = 30;
                if (preg_match('/(\d+)\s*(?:天|日)/u', $raw, $m) && (int)$m[1] <= 180) $days = max(1, (int)$m[1]);
                $aud = ['type' => 'dormant', 'days' => $days];
            } elseif (preg_match('/活跃.{0,8}(?:未付费|没买|未购买|未成交)|(?:未付费|没买|未购买|未成交).{0,8}活跃/u', $raw)) {
                $aud = ['type' => 'active_unpurchased', 'days' => 14];
            } elseif (preg_match('/新用户|新人|新注册|新增/u', $raw)) {
                $days = 7;
                if (preg_match('/(\d+)\s*(?:天|日)/u', $raw, $m)) $days = max(1, min(90, (int)$m[1]));
                $aud = ['type' => 'new', 'days' => $days];
            } elseif (preg_match('/已付费|付费用户|老客|老客户|买过|复购/u', $raw)) {
                $aud = ['type' => 'purchased'];
            } elseif (preg_match('/未付费|没买|未购买|潜客/u', $raw)) {
                $aud = ['type' => 'unpurchased'];
            } else {
                $spec = ul_nl_parse_segment($raw);
                $conds = (array)($spec['conditions'] ?? []);
                $aud = !empty($conds) ? ['type' => 'nl', 'query' => $raw] : ['type' => 'all'];
            }
        }
        $draft['audience'] = $aud;
        $label = ulo_audience_label($aud);

        if (preg_match('/优惠[券码]|券|折扣|coupon|立减|满减|打折/iu', $raw)) {
            $kind = 'percent';
            $value = 10.0;
            if (preg_match('/(?:立减|减)\s*¥?\s*(\d+(?:\.\d+)?)\s*元?/u', $raw, $m)) {
                $kind = 'fixed';
                $value = (float)$m[1];
            } elseif (preg_match('/(\d+(?:\.\d+)?)\s*折/u', $raw, $m)) {
                $value = (float)$m[1];
            } elseif (preg_match('/(\d+(?:\.\d+)?)\s*%/u', $raw, $m)) {
                $value = (float)$m[1];
            }
            $action = [
                'type'    => 'send_coupon',
                'kind'    => $kind,
                'value'   => $value,
                'subject' => '专属优惠已到账',
                'body'    => "你好 {name}，\n\n{$label}专属优惠已为你开通，下单时使用即可自动抵扣。\n\n回复这封邮件，有任何问题都可以找我。",
            ];
        } elseif (preg_match('/打标签|标签|tag/iu', $raw)) {
            $tag = '';
            if (preg_match('/[「“"]([^」”"]+)[」”"]/u', $raw, $m)) $tag = trim($m[1]);
            if ($tag === '') {
                $tag = trim((string)(preg_replace('/.*?(?:打上?|加上?|标记为?)\s*(?:标签)?\s*/u', '', $raw) ?? $raw));
                $tag = trim((string)(preg_replace('/[，。,.;；].*$/u', '', $tag) ?? $tag));
            }
            $action = ['type' => 'add_tag', 'tag' => mb_substr($tag !== '' ? $tag : 'userloop', 0, 24)];
        } elseif (preg_match('/通知|提醒管理员|告警|notify|内部/u', $raw)) {
            $action = [
                'type'  => 'notify',
                'title' => 'UserLoop 提醒：' . $draft['name'],
                'body'  => "AI 分析任务：{$raw}\n目标人群：{$label}",
            ];
        } else {
            $subject = '关于' . $label . '的下一步建议';
            if (preg_match('/主题[：:]\s*([^\n，,。]+)/u', $raw, $m)) $subject = trim($m[1]);
            $action = [
                'type'    => 'send_email',
                'subject' => $subject,
                'body'    => "你好 {name}，\n\n{$label}有一条新的行动建议：{$draft['name']}。\n\n回复这封邮件告诉我你的想法。",
            ];
        }
        $draft['action'] = $action;
        $draft['explanation'] = '识别为：' . $label . ' → ' . ulo_action_label($action) . ' → 验证「' . ulo_goal_label($goal) . '」（' . (int)$draft['window_days'] . ' 天）';

        // 有 AI 配置时让模型微调草稿（失败无感回退规则结果）
        if (AiCenter::isConfigured()) {
            try {
                $system = '你是 OpenFlow UserLoop 增长 Loop 规划器。把用户一句话转成 JSON：'
                    . '{"name":"","audience":{"type":"tag|segment|lifecycle|dormant|active|active_unpurchased|new|purchased|unpurchased|nl|all","tag":"","id":"","stage":"","days":30,"query":""},'
                    . '"action":{"type":"send_email|send_coupon|add_tag|notify","subject":"","body":"","kind":"percent|fixed","value":10,"tag":"","title":""},'
                    . '"goal_event":"purchase|form_submit|activation|page_view|signup","window_days":7,"explanation":""}。'
                    . '只输出 JSON；audience/action 的结构必须符合上述字段。';
                $user = "用户输入：{$raw}\n可用洞察：" . json_encode(
                    array_map(static fn(array $i): array => ['title' => $i['title'] ?? '', 'audience' => $i['audience'] ?? []], array_slice($insights, 0, 12)),
                    JSON_UNESCAPED_UNICODE
                ) . "\n规则草稿：" . json_encode($draft, JSON_UNESCAPED_UNICODE);
                $r = AiCenter::json($system, $user, ['temperature' => 0.2, 'feature' => 'userloop_draft', 'tier' => 'admin']);
                if (!empty($r['ok']) && is_array($r['data'] ?? null)) {
                    $ai = $r['data'];
                    if (!empty($ai['name']) && is_string($ai['name'])) $draft['name'] = mb_substr(trim($ai['name']), 0, 60);
                    if (is_array($ai['audience'] ?? null) && !empty($ai['audience']['type'])) $draft['audience'] = $ai['audience'];
                    if (is_array($ai['action'] ?? null) && !empty($ai['action']['type'])) $draft['action'] = $ai['action'];
                    if (is_string($ai['goal_event'] ?? null) && in_array($ai['goal_event'], ['purchase', 'form_submit', 'activation', 'page_view', 'signup'], true)) {
                        $draft['goal_event'] = $ai['goal_event'];
                    }
                    if (isset($ai['window_days'])) $draft['window_days'] = max(1, min(90, (int)$ai['window_days']));
                    if (!empty($ai['explanation']) && is_string($ai['explanation'])) $draft['explanation'] = trim($ai['explanation']);
                    $draft['source'] = 'ai';
                }
            } catch (\Throwable $e) {
            }
        }

        return ['ok' => true, 'draft' => $draft, 'explanation' => (string)$draft['explanation']];
    }
}
