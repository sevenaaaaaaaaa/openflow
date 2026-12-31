<?php
declare(strict_types=1);
/**
 * UserLoopEngine —— 数据洞察驱动的增长 Loop 引擎
 *
 * 与 Flow 的区别：Flow 只按触发器跑一次；Loop 是「洞察进来 → 跑一轮动作 →
 * 对照真实业务事实（付费订单 / 行为事件）回验 → 把结论写成新洞察反哺 →
 * 有效就放量触达新流入人群、无效就换动作/人群再来一圈」。
 *
 * 存储（SQLite）：
 *   ul_growth_loops        每条增长 Loop 的配置与累计效果
 *   ul_growth_loop_rounds  每一轮的执行与回验记录（含基线转化率）
 *
 * 动作执行复用 ActionExecutor 单主干（ae_execute）：send_message / issue_coupon /
 * add_tag，全部幂等、留痕、投递透明（SMTP 未配时落 mail-outbox.json）。
 */

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ActionExecutor.php';
require_once __DIR__ . '/CdpProfileStore.php';
require_once __DIR__ . '/CdpSync.php';
require_once __DIR__ . '/UserLoopInsights.php';

if (!function_exists('ulo_ensure')) {

    function ulo_ensure(): void {
        static $readyConnId = 0;
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec("CREATE TABLE IF NOT EXISTS ul_growth_loops (
            id                   TEXT PRIMARY KEY,
            name                 TEXT NOT NULL DEFAULT '',
            status               TEXT NOT NULL DEFAULT 'active',
            source               TEXT NOT NULL DEFAULT 'manual',
            insight_id           TEXT NOT NULL DEFAULT '',
            insight_title        TEXT NOT NULL DEFAULT '',
            insight_conclusion   TEXT NOT NULL DEFAULT '',
            audience_json        TEXT NOT NULL DEFAULT '{}',
            action_json          TEXT NOT NULL DEFAULT '{}',
            goal_event           TEXT NOT NULL DEFAULT 'purchase',
            window_days          INTEGER NOT NULL DEFAULT 7,
            auto_scale           INTEGER NOT NULL DEFAULT 0,
            scale_count          INTEGER NOT NULL DEFAULT 0,
            max_rounds           INTEGER NOT NULL DEFAULT 5,
            touched_total        INTEGER NOT NULL DEFAULT 0,
            converted_total      INTEGER NOT NULL DEFAULT 0,
            effective_rounds     INTEGER NOT NULL DEFAULT 0,
            ineffective_rounds   INTEGER NOT NULL DEFAULT 0,
            last_verdict         TEXT NOT NULL DEFAULT '',
            holdout_pct          INTEGER NOT NULL DEFAULT 0,
            created_by           TEXT NOT NULL DEFAULT 'admin',
            created_at           TEXT NOT NULL DEFAULT '',
            updated_at           TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE TABLE IF NOT EXISTS ul_growth_loop_rounds (
            id                 TEXT PRIMARY KEY,
            loop_id            TEXT NOT NULL DEFAULT '',
            round_no           INTEGER NOT NULL DEFAULT 1,
            status             TEXT NOT NULL DEFAULT 'verifying',
            audience_count     INTEGER NOT NULL DEFAULT 0,
            touched_count      INTEGER NOT NULL DEFAULT 0,
            failed_count       INTEGER NOT NULL DEFAULT 0,
            converted_count    INTEGER NOT NULL DEFAULT 0,
            revenue            REAL NOT NULL DEFAULT 0,
            baseline_rate      REAL NOT NULL DEFAULT 0,
            rate               REAL NOT NULL DEFAULT 0,
            goal_event         TEXT NOT NULL DEFAULT '',
            window_days        INTEGER NOT NULL DEFAULT 7,
            started_at         TEXT NOT NULL DEFAULT '',
            verify_due_at      TEXT NOT NULL DEFAULT '',
            verified_at        TEXT NOT NULL DEFAULT '',
            touched_json       TEXT NOT NULL DEFAULT '[]',
            holdout_count      INTEGER NOT NULL DEFAULT 0,
            holdout_json       TEXT NOT NULL DEFAULT '[]',
            holdout_rate       REAL NOT NULL DEFAULT 0,
            action_result_json TEXT NOT NULL DEFAULT '{}',
            verify_json        TEXT NOT NULL DEFAULT '{}',
            note               TEXT NOT NULL DEFAULT ''
        )");
        // 增量对照（第三期）：老库平滑补齐
        try { $conn->exec("ALTER TABLE ul_growth_loops ADD COLUMN holdout_pct INTEGER NOT NULL DEFAULT 0"); } catch (\Throwable $e) {}
        try { $conn->exec("ALTER TABLE ul_growth_loop_rounds ADD COLUMN holdout_count INTEGER NOT NULL DEFAULT 0"); } catch (\Throwable $e) {}
        try { $conn->exec("ALTER TABLE ul_growth_loop_rounds ADD COLUMN holdout_json TEXT NOT NULL DEFAULT '[]'"); } catch (\Throwable $e) {}
        try { $conn->exec("ALTER TABLE ul_growth_loop_rounds ADD COLUMN holdout_rate REAL NOT NULL DEFAULT 0"); } catch (\Throwable $e) {}
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_ul_gl_round_loop ON ul_growth_loop_rounds(loop_id, round_no)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_ul_gl_status ON ul_growth_loops(status, auto_scale)");

        $readyConnId = $cid;
    }

    function ulo_table_exists(string $table): bool {
        try {
            return (bool)Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name = ? LIMIT 1", [$table]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    function ulo_loop_hydrate(array $r): array {
        return [
            'id'                 => (string)($r['id'] ?? ''),
            'name'               => (string)($r['name'] ?? ''),
            'status'             => (string)($r['status'] ?? 'active'),
            'source'             => (string)($r['source'] ?? 'manual'),
            'insight_id'         => (string)($r['insight_id'] ?? ''),
            'insight_title'      => (string)($r['insight_title'] ?? ''),
            'insight_conclusion' => (string)($r['insight_conclusion'] ?? ''),
            'audience'           => json_decode((string)($r['audience_json'] ?? '{}'), true) ?: [],
            'action'             => json_decode((string)($r['action_json'] ?? '{}'), true) ?: [],
            'goal_event'         => (string)($r['goal_event'] ?? 'purchase'),
            'window_days'        => (int)($r['window_days'] ?? 7),
            'auto_scale'         => !empty($r['auto_scale']),
            'scale_count'        => (int)($r['scale_count'] ?? 0),
            'max_rounds'         => (int)($r['max_rounds'] ?? 5),
            'touched_total'      => (int)($r['touched_total'] ?? 0),
            'converted_total'    => (int)($r['converted_total'] ?? 0),
            'effective_rounds'   => (int)($r['effective_rounds'] ?? 0),
            'ineffective_rounds' => (int)($r['ineffective_rounds'] ?? 0),
            'last_verdict'       => (string)($r['last_verdict'] ?? ''),
            'holdout_pct'        => (int)($r['holdout_pct'] ?? 0),
            'created_by'         => (string)($r['created_by'] ?? 'admin'),
            'created_at'         => (string)($r['created_at'] ?? ''),
            'updated_at'         => (string)($r['updated_at'] ?? ''),
        ];
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    function ulo_round_hydrate(array $r): array {
        return [
            'id'                 => (string)($r['id'] ?? ''),
            'loop_id'            => (string)($r['loop_id'] ?? ''),
            'round_no'           => (int)($r['round_no'] ?? 1),
            'status'             => (string)($r['status'] ?? 'verifying'),
            'audience_count'     => (int)($r['audience_count'] ?? 0),
            'touched_count'      => (int)($r['touched_count'] ?? 0),
            'failed_count'       => (int)($r['failed_count'] ?? 0),
            'converted_count'    => (int)($r['converted_count'] ?? 0),
            'revenue'            => (float)($r['revenue'] ?? 0),
            'baseline_rate'      => (float)($r['baseline_rate'] ?? 0),
            'rate'               => (float)($r['rate'] ?? 0),
            'goal_event'         => (string)($r['goal_event'] ?? ''),
            'window_days'        => (int)($r['window_days'] ?? 7),
            'started_at'         => (string)($r['started_at'] ?? ''),
            'verify_due_at'      => (string)($r['verify_due_at'] ?? ''),
            'verified_at'        => (string)($r['verified_at'] ?? ''),
            'touched'            => json_decode((string)($r['touched_json'] ?? '[]'), true) ?: [],
            'holdout_count'      => (int)($r['holdout_count'] ?? 0),
            'holdout'            => json_decode((string)($r['holdout_json'] ?? '[]'), true) ?: [],
            'holdout_rate'       => (float)($r['holdout_rate'] ?? 0),
            'action_result'      => json_decode((string)($r['action_result_json'] ?? '{}'), true) ?: [],
            'verify'             => json_decode((string)($r['verify_json'] ?? '{}'), true) ?: [],
            'note'               => (string)($r['note'] ?? ''),
        ];
    }

    /**
     * @param array<string,mixed> $aud
     * @return array<string,mixed>
     */
    function ulo_normalize_audience(array $aud): array {
        $type = (string)($aud['type'] ?? '');
        $allowed = ['all', 'tag', 'segment', 'lifecycle', 'dormant', 'active', 'active_unpurchased', 'new', 'purchased', 'unpurchased', 'nl'];
        if (!in_array($type, $allowed, true)) return [];
        $out = ['type' => $type];
        switch ($type) {
            case 'tag':
                $tag = trim((string)($aud['tag'] ?? ''));
                if ($tag === '') return [];
                $out['tag'] = $tag;
                break;
            case 'segment':
                $sid = trim((string)($aud['id'] ?? ''));
                if ($sid === '') return [];
                $out['id'] = $sid;
                $name = trim((string)($aud['name'] ?? ''));
                if ($name === '') {
                    foreach (ulo_segments() as $s) {
                        if ((string)($s['id'] ?? '') === $sid) { $name = trim((string)($s['name'] ?? '')); break; }
                    }
                }
                if ($name !== '') $out['name'] = $name;
                break;
            case 'lifecycle':
                $stage = strtolower(trim((string)($aud['stage'] ?? '')));
                if ($stage === '') return [];
                $out['stage'] = $stage;
                break;
            case 'dormant':
            case 'active':
            case 'active_unpurchased':
            case 'new':
                $default = $type === 'new' ? 7 : ($type === 'dormant' ? 30 : 14);
                $days = (int)($aud['days'] ?? $default);
                $out['days'] = max(1, min(365, $days > 0 ? $days : $default));
                break;
            case 'nl':
                $q = trim((string)($aud['query'] ?? ''));
                if ($q === '') return [];
                $out['query'] = $q;
                break;
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $action
     * @return array<string,mixed>
     */
    /**
     * 内容变体（第三期 · 个性化内容真的不同）：每条变体可覆盖 subject / body，
     * 按 (实验, 人) 稳定分流——同一人跨轮次保持同一变体，才能比较不同文案的效果。
     * 少于两条等于没做对照，直接忽略。
     *
     * @return list<array{id:string,weight:int,name:string,subject:string,body:string}>
     */
    function ulo_normalize_variants($in): array {
        if (!is_array($in)) return [];
        $out = [];
        $seen = [];
        foreach (array_values($in) as $i => $v) {
            if (!is_array($v)) continue;
            $id = trim((string)($v['id'] ?? ''));
            if ($id === '') $id = chr(65 + (int)$i);
            if (isset($seen[$id])) continue;
            $seen[$id] = true;
            $vs = trim((string)($v['subject'] ?? ''));
            $vb = trim((string)($v['body'] ?? ''));
            if ($vs === '' && $vb === '') continue;
            $out[] = [
                'id'      => $id,
                'weight'  => max(1, (int)($v['weight'] ?? 50)),
                'name'    => trim((string)($v['name'] ?? $id)),
                'subject' => $vs,
                'body'    => $vb,
            ];
        }
        return count($out) >= 2 ? $out : [];
    }

    function ulo_normalize_action(array $action): array {
        $type = (string)($action['type'] ?? '');
        $subject = trim((string)($action['subject'] ?? ''));
        $body = trim((string)($action['body'] ?? ''));
        $variants = ulo_normalize_variants($action['variants'] ?? null);
        switch ($type) {
            case 'send_email': {
                $out = [
                    'type'    => 'send_email',
                    'subject' => $subject !== '' ? $subject : '来自 UserLoop 的消息',
                    'body'    => $body !== '' ? $body : "你好 {name}，\n\n这是来自 UserLoop 的一条消息。",
                ];
                if ($variants) $out['variants'] = $variants;
                return $out;
            }
            case 'send_coupon':
                $kind = (string)($action['kind'] ?? 'percent');
                if (!in_array($kind, ['percent', 'fixed'], true)) $kind = 'percent';
                $val = (float)($action['value'] ?? 10.0);
                $out = [
                    'type'    => 'send_coupon',
                    'kind'    => $kind,
                    'value'   => max(0.0, $val),
                    'subject' => $subject !== '' ? $subject : '专属优惠已到账',
                    'body'    => $body !== '' ? $body : "你好 {name}，\n\n你的专属优惠已开通，下单时使用即可自动抵扣。",
                ];
                if ($variants) $out['variants'] = $variants;
                return $out;
            case 'add_tag':
                $tag = trim((string)($action['tag'] ?? ''));
                if ($tag === '') return [];
                return ['type' => 'add_tag', 'tag' => $tag];
            case 'notify':
                return [
                    'type'  => 'notify',
                    'title' => trim((string)($action['title'] ?? '')) ?: 'UserLoop 提醒',
                    'body'  => $body !== '' ? $body : ($subject !== '' ? $subject : ''),
                ];
        }
        return [];
    }

    /**
     * 创建一条增长 Loop（支持从洞察一键创建）
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    function ulo_loop_create(array $input, string $operator = 'admin'): array {
        ulo_ensure();
        $insightId = trim((string)($input['insight_id'] ?? ''));
        $name = trim((string)($input['name'] ?? ''));
        $source = trim((string)($input['source'] ?? ($insightId !== '' ? 'insight' : 'manual')));
        $audience = is_array($input['audience'] ?? null) ? $input['audience'] : [];
        $action = is_array($input['action'] ?? null) ? $input['action'] : [];
        $goal = trim((string)($input['goal_event'] ?? ''));
        $window = (int)($input['window_days'] ?? 0);
        $insight = null;

        if ($insightId !== '') {
            $insight = ulo_insight_by_id($insightId);
            if ($insight === null) return ['ok' => false, 'error' => 'insight_not_found'];
            if (!$audience) $audience = (array)($insight['audience'] ?? []);
            if (!$action) $action = (array)($insight['action'] ?? []);
            if ($goal === '') $goal = (string)($insight['goal_event'] ?? 'purchase');
            if ($window <= 0) $window = (int)($insight['window_days'] ?? 7);
            if ($name === '') $name = (string)($insight['title'] ?? '');
        }

        $audience = ulo_normalize_audience($audience);
        if ($audience === []) return ['ok' => false, 'error' => 'audience_required'];
        $action = ulo_normalize_action($action);
        if ($action === []) return ['ok' => false, 'error' => 'action_required'];

        if ($goal === '') $goal = 'purchase';
        $goal = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $goal) ?? 'purchase');
        if ($goal === '') $goal = 'purchase';
        $window = $window > 0 ? min(90, $window) : 7;
        if ($name === '') $name = 'Loop · ' . ulo_audience_label($audience);
        $name = mb_substr($name, 0, 80);
        $autoScale = !empty($input['auto_scale']) ? 1 : 0;
        $maxRounds = max(1, min(20, (int)($input['max_rounds'] ?? 5)));
        // 增量对照：每轮留出一定比例的人不触达，回验时用「触达组 vs 对照组」判定（0 = 关闭）
        $holdoutPct = max(0, min(50, (int)($input['holdout_pct'] ?? 0)));

        $preview = count(ulo_audience_resolve($audience, 2000));
        $nowTs = time();
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs);
        $id = 'gl_' . gmdate('YmdHis', $nowTs) . '_' . substr(bin2hex(random_bytes(4)), 0, 6);

        Database::execute(
            "INSERT INTO ul_growth_loops
             (id, name, status, source, insight_id, insight_title, insight_conclusion, audience_json, action_json,
              goal_event, window_days, auto_scale, scale_count, max_rounds, touched_total, converted_total,
              effective_rounds, ineffective_rounds, last_verdict, holdout_pct, created_by, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $id, $name, 'active', $source, $insightId,
                (string)($insight['title'] ?? ''),
                (string)($insight['conclusion'] ?? ''),
                json_encode($audience, JSON_UNESCAPED_UNICODE),
                json_encode($action, JSON_UNESCAPED_UNICODE),
                $goal, $window, $autoScale, 0, $maxRounds, 0, 0, 0, 0, '',
                $holdoutPct, $operator !== '' ? $operator : 'admin', $nowIso, $nowIso,
            ]
        );
        return ['ok' => true, 'loop' => ulo_loop_get($id), 'audience_preview' => $preview];
    }

    /** @return array<string,mixed>|null */
    function ulo_loop_get(string $id): ?array {
        ulo_ensure();
        $rows = Database::query("SELECT * FROM ul_growth_loops WHERE id = ? LIMIT 1", [$id]);
        return $rows ? ulo_loop_hydrate($rows[0]) : null;
    }

    /** @return list<array<string,mixed>> */
    function ulo_loop_list(?string $status = null, int $limit = 100): array {
        ulo_ensure();
        $sql = "SELECT * FROM ul_growth_loops";
        $args = [];
        if ($status !== null && $status !== '') {
            $sql .= " WHERE status = ?";
            $args[] = $status;
        } else {
            $sql .= " WHERE status <> 'archived'";
        }
        $sql .= " ORDER BY updated_at DESC LIMIT " . max(1, min(200, $limit));
        return array_map('ulo_loop_hydrate', Database::query($sql, $args));
    }

    /** @return array<string,mixed>|null */
    function ulo_loop_round(string $id): ?array {
        ulo_ensure();
        $rows = Database::query("SELECT * FROM ul_growth_loop_rounds WHERE id = ? LIMIT 1", [$id]);
        return $rows ? ulo_round_hydrate($rows[0]) : null;
    }

    /** @return list<array<string,mixed>> */
    function ulo_loop_rounds(string $loopId, int $limit = 20): array {
        ulo_ensure();
        $rows = Database::query(
            "SELECT * FROM ul_growth_loop_rounds WHERE loop_id = ? ORDER BY round_no DESC LIMIT " . max(1, min(100, $limit)),
            [$loopId]
        );
        return array_map('ulo_round_hydrate', $rows);
    }

    /** @param array<string,mixed> $round @return list<string> */
    function ulo_round_touched_keys(array $round): array {
        $keys = [];
        foreach ((array)($round['touched'] ?? []) as $t) {
            if (is_array($t)) {
                $k = (string)($t['key'] ?? '');
                if ($k !== '') $keys[] = $k;
            } elseif (is_string($t) && $t !== '') {
                $keys[] = $t;
            }
        }
        return array_values(array_unique($keys));
    }

    /** @return list<array{key:string,email:string,member_id:string,amount:float,ts:int,source:string}> */
    function ulo_paid_orders(): array {
        $out = [];
        try {
            if (ulo_table_exists('pf_orders')) {
                foreach (Database::query("SELECT order_no, email, amount, paid_at, created_at FROM pf_orders WHERE status = 'paid'") as $r) {
                    $tsStr = trim((string)($r['paid_at'] ?? '')) !== '' ? (string)$r['paid_at'] : (string)($r['created_at'] ?? '');
                    $ts = strtotime($tsStr) ?: 0;
                    if ($ts <= 0) continue;
                    $out[] = [
                        'key'       => (string)($r['order_no'] ?? ''),
                        'email'     => strtolower(trim((string)($r['email'] ?? ''))),
                        'member_id' => '',
                        'amount'    => (float)($r['amount'] ?? 0),
                        'ts'        => $ts,
                        'source'    => 'payflow',
                    ];
                }
            }
        } catch (\Throwable $e) {
        }
        try {
            if (!function_exists('shop_all_orders') && is_file(__DIR__ . '/ShopSystem.php')) {
                require_once __DIR__ . '/ShopSystem.php';
            }
            if (function_exists('shop_all_orders')) {
                $members = ulo_members_map();
                $dbMembers = [];
                try {
                    if (ulo_table_exists('members')) {
                        foreach (Database::query("SELECT id, email FROM members") as $m) {
                            $mid = (string)($m['id'] ?? '');
                            $em = strtolower(trim((string)($m['email'] ?? '')));
                            if ($mid !== '' && $em !== '') $dbMembers[$mid] = $em;
                        }
                    }
                } catch (\Throwable $e) {
                }
                foreach (shop_all_orders() as $o) {
                    if (!is_array($o) || ($o['status'] ?? '') !== 'paid') continue;
                    $tsStr = trim((string)($o['paid_at'] ?? '')) !== '' ? (string)$o['paid_at'] : (string)($o['created_at'] ?? '');
                    $ts = strtotime($tsStr) ?: 0;
                    if ($ts <= 0) continue;
                    $email = strtolower(trim((string)($o['email'] ?? '')));
                    $mid = (string)($o['member_id'] ?? '');
                    if ($email === '' && $mid !== '') {
                        if (isset($members['by_id'][$mid]['email'])) $email = (string)$members['by_id'][$mid]['email'];
                        elseif (isset($dbMembers[$mid])) $email = $dbMembers[$mid];
                        elseif (str_contains($mid, '@')) $email = strtolower(trim($mid));
                    }
                    $out[] = [
                        'key'       => (string)($o['id'] ?? ''),
                        'email'     => $email,
                        'member_id' => $mid,
                        'amount'    => (float)($o['amount'] ?? 0),
                        'ts'        => $ts,
                        'source'    => 'shop',
                    ];
                }
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /** @return list<array{uid:string,member_id:string,member_email:string,event:string,ts:int}> */
    function ulo_goal_events(string $event): array {
        $out = [];
        if ($event === '' || $event === 'purchase') return [];
        try {
            if (!ulo_table_exists('events')) return [];
            foreach (Database::query(
                "SELECT uid, member_id, member_email, event, created_at, ts FROM events WHERE event = ? ORDER BY id DESC LIMIT 5000",
                [$event]
            ) as $r) {
                $ts = (int)($r['ts'] ?? 0);
                if ($ts > 10000000000) $ts = (int)floor($ts / 1000);
                if ($ts <= 0) $ts = strtotime((string)($r['created_at'] ?? '')) ?: 0;
                if ($ts <= 0) continue;
                $out[] = [
                    'uid'          => (string)($r['uid'] ?? ''),
                    'member_id'    => (string)($r['member_id'] ?? ''),
                    'member_email' => strtolower(trim((string)($r['member_email'] ?? ''))),
                    'event'        => (string)($r['event'] ?? ''),
                    'ts'           => $ts,
                ];
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /**
     * 某个用户是否在 [fromTs, toTs] 窗口内完成目标
     *
     * @param array<string,mixed> $user
     * @param list<array<string,mixed>> $paidOrders
     * @param list<array<string,mixed>> $goalEvents
     * @return array{converted:bool,revenue:float}
     */
    function ulo_user_converted(array $user, string $goal, int $fromTs, int $toTs, array $paidOrders, array $goalEvents): array {
        if ($toTs < $fromTs) return ['converted' => false, 'revenue' => 0.0];
        $email = strtolower(trim((string)($user['email'] ?? '')));
        $mid = (string)($user['member_id'] ?? '');
        $vid = (string)($user['visitor_id'] ?? '');
        $key = (string)($user['key'] ?? '');

        if ($goal === 'purchase') {
            $orders = 0;
            $rev = 0.0;
            foreach ($paidOrders as $o) {
                $ts = (int)($o['ts'] ?? 0);
                if ($ts < $fromTs || $ts > $toTs) continue;
                $oEmail = strtolower(trim((string)($o['email'] ?? '')));
                $oMid = (string)($o['member_id'] ?? '');
                $match = false;
                if ($email !== '' && $oEmail !== '' && $email === $oEmail) $match = true;
                if (!$match && $mid !== '' && $oMid !== '' && $mid === $oMid) $match = true;
                if (!$match && $key !== '' && $oMid !== '' && $key === $oMid) $match = true;
                if (!$match && $email !== '' && $oMid !== '' && $oMid === $email) $match = true;
                if (!$match) continue;
                $orders++;
                $rev += (float)($o['amount'] ?? 0);
            }
            return ['converted' => $orders > 0, 'revenue' => round($rev, 2)];
        }

        foreach ($goalEvents as $ev) {
            $ts = (int)($ev['ts'] ?? 0);
            if ($ts < $fromTs || $ts > $toTs) continue;
            $eu = (string)($ev['uid'] ?? '');
            $em = (string)($ev['member_email'] ?? '');
            $emid = (string)($ev['member_id'] ?? '');
            if ($vid !== '' && $eu !== '' && $eu === $vid) return ['converted' => true, 'revenue' => 0.0];
            if ($email !== '' && $em !== '' && $em === $email) return ['converted' => true, 'revenue' => 0.0];
            if ($mid !== '' && $emid !== '' && $emid === $mid) return ['converted' => true, 'revenue' => 0.0];
            if ($key !== '' && $eu !== '' && ($eu === $key || $eu === $email || $eu === $mid)) return ['converted' => true, 'revenue' => 0.0];
        }
        return ['converted' => false, 'revenue' => 0.0];
    }

    /**
     * 对单个用户执行一轮动作
     *
     * @param array<string,mixed> $action
     * @param array<string,mixed> $loop
     * @param array<string,mixed> $u
     * @return array<string,mixed>
     */
    function ulo_execute_action_for_user(
        string $type,
        array $action,
        array $loop,
        string $roundId,
        int $roundNo,
        array $u,
        string $operator,
        int $nowTs,
        int $windowDays
    ): array {
        $vid = (string)($u['visitor_id'] ?? '');
        $email = strtolower(trim((string)($u['email'] ?? '')));
        $mid = (string)($u['member_id'] ?? '');
        $key = (string)($u['key'] ?? '');
        $name = (string)($u['name'] ?? '');

        // 触达护栏（2026-12-30 接入）：抑制名单与频控此前只接在 AutomationSystem / UserLoopTouch 旧路径上，
        // Growth Loop 直调 ae_execute 时没有任何护栏。被跳过的人既不算失败、也不算触达。
        $freqKey = $mid !== '' ? $mid : $key;
        if ($type === 'send_email' || $type === 'send_coupon') {
            if ($email !== '' && is_file(__DIR__ . '/EmailDeliverability.php')) {
                require_once __DIR__ . '/EmailDeliverability.php';
                if (function_exists('email_is_suppressed') && email_is_suppressed($email)) {
                    return ['ok' => false, 'skipped' => true, 'mode' => 'suppressed', 'error' => 'suppressed'];
                }
            }
            if ($freqKey !== '' && is_file(__DIR__ . '/FrequencyCap.php')) {
                require_once __DIR__ . '/FrequencyCap.php';
                if (function_exists('freq_can_send') && !freq_can_send($freqKey, 'email')) {
                    return ['ok' => false, 'skipped' => true, 'mode' => 'freq_capped', 'error' => 'freq_capped'];
                }
            }
        }
        $vars = [
            '{name}'  => $name !== '' ? $name : ($email !== '' ? $email : $key),
            '{email}' => $email,
            '{tag}'   => implode(',', array_map('strval', (array)($u['tags'] ?? []))),
        ];
        $render = static function (string $tpl) use ($vars): string {
            return strtr($tpl, $vars);
        };
        $loopId = (string)($loop['id'] ?? '');
        $idem = 'ulo:' . $loopId . ':r' . $roundNo . ':' . $key . ':' . $type;
        $title = 'UserLoop · ' . (string)($loop['name'] ?? 'Loop');
        $base = [
            'idempotency_key'    => $idem,
            'decision_kind'      => 'userloop_growth',
            'decision_id'        => $roundId,
            'operator'           => $operator,
            'verify_window_days' => $windowDays,
            'now_ts'             => $nowTs,
        ];

        // 内容变体：按 (实验, 人) 稳定分流；同一人跨轮次保持同一变体
        $variantId = '';
        $variantSubject = '';
        $variantBody = '';
        $variants = is_array($action['variants'] ?? null) ? array_values($action['variants']) : [];
        if ($variants && $key !== '') {
            $expId = 'loop_' . $loopId;
            $asg = function_exists('ul_ab_record_assignment') ? ul_ab_record_assignment($expId, $key) : ['ok' => false];
            if (!empty($asg['ok'])) {
                $variantId = (string)($asg['variant'] ?? '');
            } elseif (function_exists('ab_assign_variant')) {
                $variantId = (string)(ab_assign_variant($expId, $key, $variants)['id'] ?? '');
            }
            foreach ($variants as $v) {
                if ((string)($v['id'] ?? '') === $variantId) {
                    $variantSubject = (string)($v['subject'] ?? '');
                    $variantBody = (string)($v['body'] ?? '');
                    break;
                }
            }
        }

        if ($type === 'send_email') {
            if ($email === '' || !str_contains($email, '@')) return ['ok' => false, 'error' => 'missing_email'];
            $subject = $render($variantSubject !== '' ? $variantSubject : (string)($action['subject'] ?? ''));
            $body = $render($variantBody !== '' ? $variantBody : (string)($action['body'] ?? ''));
            $res = ae_execute($base + [
                'action_type' => 'send_message',
                'title'       => $title . ' · 邮件',
                'target_ref'  => $email,
                'params'      => [
                    'to'      => $email,
                    'subject' => $subject,
                    'body'    => $body,
                    'meta'    => ['track_campaign' => 'ulo:' . $roundId, 'loop_id' => $loopId, 'round_id' => $roundId],
                ],
            ]);
            $mode = (string)($res['execution']['execution']['delivery_mode'] ?? '');
            $reached = $mode === 'mail_sent';   // 只有真的发出才算触达；outbox_queued 不算
            if ($reached && $freqKey !== '' && function_exists('freq_log')) {
                try { freq_log($freqKey, 'email', $subject); } catch (\Throwable $e) {}
            }
            return [
                'ok'           => !empty($res['ok']) && $reached,
                'mode'         => $mode !== '' ? $mode : 'queued',
                'delivered'    => $reached,
                'variant'      => $variantId,
                'error'        => $reached ? (string)($res['error'] ?? '') : ('not_delivered:' . ($mode !== '' ? $mode : 'unknown')),
                'execution_id' => (string)($res['execution']['id'] ?? ''),
            ];
        }

        if ($type === 'send_coupon') {
            if ($email === '' || !str_contains($email, '@')) return ['ok' => false, 'error' => 'missing_email'];
            $code = 'UL' . strtoupper(substr(hash('sha256', $loopId . '|' . $roundNo . '|' . $key), 0, 8));
            $subject = $render($variantSubject !== '' ? $variantSubject : (string)($action['subject'] ?? '专属优惠已到账'));
            $body = $render($variantBody !== '' ? $variantBody : (string)($action['body'] ?? '你好 {name}，你的专属优惠已开通。'));
            $res = ae_execute($base + [
                'action_type' => 'issue_coupon',
                'title'       => $title . ' · 发券',
                'target_ref'  => $email,
                'params'      => [
                    'coupon_code'  => $code,
                    'coupon_kind'  => (string)($action['kind'] ?? 'percent'),
                    'coupon_value' => (float)($action['value'] ?? 10),
                    'max_uses'     => 1,
                    'expires_at'   => gmdate('Y-m-d\TH:i:s\Z', $nowTs + $windowDays * 86400),
                    'subject'      => $subject,
                    'body'         => $body,
                    'meta'         => ['track_campaign' => 'ulo:' . $roundId, 'loop_id' => $loopId, 'round_id' => $roundId],
                ],
            ]);
            // 券已真实发放，但用户只有收到通知才知道；未真正发出时不得计为触达
            $mode = (string)($res['execution']['execution']['message']['delivery_mode'] ?? '');
            $reached = $mode === 'mail_sent';
            if ($reached && $freqKey !== '' && function_exists('freq_log')) {
                try { freq_log($freqKey, 'email', $subject); } catch (\Throwable $e) {}
            }
            return [
                'ok'           => !empty($res['ok']) && $reached,
                'mode'         => 'coupon:' . $code,
                'delivered'    => $reached,
                'variant'      => $variantId,
                'error'        => $reached ? (string)($res['error'] ?? '') : ('not_delivered:' . ($mode !== '' ? $mode : 'unknown')),
                'execution_id' => (string)($res['execution']['id'] ?? ''),
            ];
        }

        if ($type === 'add_tag') {
            $tag = trim((string)($action['tag'] ?? ''));
            if ($tag === '') return ['ok' => false, 'error' => 'missing_tag'];
            // 1) 写入 CDP 画像标签（供 Insight 自动汇总与人群筛选立即看到）
            $profile = is_array($u['profile'] ?? null) ? $u['profile'] : [];
            if ($profile === [] && $vid !== '') $profile = cdp_profile_get($vid) ?? [];
            $profileWritten = false;
            if ($profile !== [] && $vid !== '') {
                $tags = is_array($profile['tags'] ?? null) ? $profile['tags'] : [];
                $tags[$tag] = [
                    'type'    => 'userloop',
                    'by'      => $operator,
                    'at'      => gmdate('Y-m-d\TH:i:s\Z', $nowTs),
                    'loop_id' => $loopId,
                ];
                $profile['tags'] = $tags;
                cdp_profile_put($vid, $profile);
                $profileWritten = true;
            }
            // 2) 同步 cdp_customers 并走单主干审计
            $custId = '';
            try {
                cdp_ensure_table();
                $cust = cdp_find($email, $mid, $vid);
                if (!$cust && ($vid !== '' || $email !== '' || $mid !== '')) {
                    $cust = cdp_get_or_create($vid !== '' ? $vid : ($email !== '' ? $email : $mid), $mid, $email);
                }
                if ($cust) $custId = (string)($cust['id'] ?? '');
            } catch (\Throwable $e) {
            }
            $res = ['ok' => true, 'error' => ''];
            if ($custId !== '') {
                $res = ae_execute($base + [
                    'action_type' => 'add_tag',
                    'title'       => $title . ' · 打标签 #' . $tag,
                    'target_ref'  => $custId,
                    'params'      => ['tag' => $tag],
                ]);
            }
            $ok = !empty($res['ok']) && ($profileWritten || $custId !== '');
            return [
                'ok'           => $ok,
                'mode'         => 'tag:' . $tag,
                'error'        => $ok ? '' : ((string)($res['error'] ?? '') ?: 'tag_failed'),
                'execution_id' => (string)($res['execution']['id'] ?? ''),
            ];
        }

        return ['ok' => false, 'error' => 'unsupported_action'];
    }

    /**
     * 跑一轮：解析最新人群（自动排除此前已触达的人）→ 执行动作 → 进入验证倒计时
     *
     * @param array<string,mixed> $opts now_ts, operator, max_touch, audience(可选覆盖), action(可选覆盖)
     * @return array<string,mixed>
     */
    function ulo_loop_run_round(string $loopId, array $opts = []): array {
        ulo_ensure();
        $loop = ulo_loop_get($loopId);
        if (!$loop) return ['ok' => false, 'error' => 'loop_not_found', 'message' => 'Loop 不存在'];
        if (($loop['status'] ?? '') !== 'active') return ['ok' => false, 'error' => 'loop_not_active', 'message' => 'Loop 已暂停或归档，请先恢复运行'];

        $nowTs = isset($opts['now_ts']) ? (int)$opts['now_ts'] : time();
        $operator = trim((string)($opts['operator'] ?? 'admin')) ?: 'admin';
        $maxTouch = max(1, min(1000, (int)($opts['max_touch'] ?? 500)));
        $windowDays = max(1, (int)($loop['window_days'] ?? 7));
        $goalEvent = (string)($loop['goal_event'] ?? 'purchase');

        $rounds = ulo_loop_rounds($loopId, 100);
        $roundNo = 1;
        $prevTouched = [];
        foreach ($rounds as $r) {
            $roundNo = max($roundNo, (int)$r['round_no'] + 1);
            foreach (ulo_round_touched_keys($r) as $k) $prevTouched[$k] = true;
        }

        $audience = $loop['audience'];
        if (isset($opts['audience']) && is_array($opts['audience'])) {
            $ov = ulo_normalize_audience($opts['audience']);
            if ($ov !== []) $audience = $ov;
        }
        $action = $loop['action'];
        if (isset($opts['action']) && is_array($opts['action'])) {
            $oa = ulo_normalize_action($opts['action']);
            if ($oa !== []) $action = $oa;
        }

        $resolved = ulo_audience_resolve($audience, 2000);
        $fresh = [];
        foreach ($resolved as $u) {
            if (isset($prevTouched[(string)$u['key']])) continue;
            $fresh[] = $u;
        }
        $excluded = count($resolved) - count($fresh);
        if (empty($fresh)) {
            return [
                'ok'             => false,
                'error'          => 'no_new_audience',
                'message'        => '没有新增可触达用户（此前已触达 ' . count($prevTouched) . ' 人，本轮人群 ' . count($resolved) . ' 人）。等新数据流入或扩大筛选条件后再跑下一轮。',
                'resolved_count' => count($resolved),
                'excluded_count' => $excluded,
            ];
        }

        $targets = array_slice($fresh, 0, $maxTouch);
        $audienceCount = count($targets);
        $roundId = 'glr_' . gmdate('YmdHis', $nowTs) . '_' . substr(bin2hex(random_bytes(4)), 0, 6);

        // 增量对照（第三期）：按比例留出对照组，本轮不触达；回验时用「触达组 vs 对照组」判定，
        // 才能回答「不做这次触达会怎样」。分组用稳定哈希（Loop+轮次+人），重跑不会重新洗牌。
        $holdoutPct = max(0, min(50, (int)($loop['holdout_pct'] ?? 0)));
        $holdout = [];
        if ($holdoutPct > 0) {
            $treatment = [];
            foreach ($targets as $u) {
                $k = (string)($u['key'] ?? '');
                $bucket = abs(crc32($loopId . '|' . $roundNo . '|' . $k)) % 100;
                if ($k !== '' && $bucket < $holdoutPct) {
                    $holdout[] = [
                        'key'        => $k,
                        'email'      => (string)($u['email'] ?? ''),
                        'member_id'  => (string)($u['member_id'] ?? ''),
                        'visitor_id' => (string)($u['visitor_id'] ?? ''),
                    ];
                } else {
                    $treatment[] = $u;
                }
            }
            $targets = $treatment;
        }
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs);
        $dueIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs + $windowDays * 86400);
        $type = (string)($action['type'] ?? '');

        // 内容变体：先登记实验定义（每轮一次），再由逐人执行按 (实验,人) 稳定分流
        $actionVariants = is_array($action['variants'] ?? null) ? array_values($action['variants']) : [];
        $variantCounts = [];
        if ($actionVariants) {
            if (!function_exists('ul_ab_save_experiment') && is_file(__DIR__ . '/AbTestStats.php')) {
                require_once __DIR__ . '/AbTestStats.php';
            }
            if (function_exists('ul_ab_save_experiment')) {
                ul_ab_save_experiment([
                    'id'         => 'loop_' . $loopId,
                    'name'       => (string)($loop['name'] ?? $loopId),
                    'channel'    => 'userloop',
                    'goal_event' => $goalEvent,
                    'variants'   => array_map(static fn(array $v): array => [
                        'id'     => (string)($v['id'] ?? 'A'),
                        'weight' => (int)($v['weight'] ?? 50),
                        'name'   => (string)($v['name'] ?? ($v['id'] ?? 'A')),
                    ], $actionVariants),
                    'enabled'    => 1,
                ]);
            }
        }

        $touched = [];
        $failed = 0;
        $notDelivered = 0;   // 动作执行了但消息没真正发出（仅落发件队列）
        $skipped = 0;        // 被抑制名单 / 频控主动跳过（不算失败，也不算触达）
        $adminNotified = false;
        $results = [];
        $tagApplied = false;

        if ($type === 'notify') {
            $nTitle = trim((string)($action['title'] ?? '')) ?: ('UserLoop · ' . (string)$loop['name'] . ' 第 ' . $roundNo . ' 轮');
            $nBody = trim((string)($action['body'] ?? '')) ?: ('本轮目标人群 ' . count($targets) . ' 人，请到 UserLoop 查看。');
            $notified = false;
            if (function_exists('notify')) {
                try {
                    notify('system', $nTitle, $nBody, '/automation', 'all');
                    $notified = true;
                } catch (\Throwable $e) {
                }
            }
            if ($notified) {
                // notify 只通知管理员，不构成对用户的触达：不得计入 touched（否则触达数虚高）
                $adminNotified = true;
                $results[] = ['ok' => true, 'mode' => 'notify', 'error' => ''];
            } else {
                $failed = count($targets);
                $results[] = ['ok' => false, 'mode' => 'notify', 'error' => 'notify_unavailable'];
            }
        } else {
            foreach ($targets as $u) {
                $r = ulo_execute_action_for_user($type, $action, $loop, $roundId, $roundNo, $u, $operator, $nowTs, $windowDays);
                $vid = (string)($r['variant'] ?? '');
                if ($vid !== '') $variantCounts[$vid] = ($variantCounts[$vid] ?? 0) + 1;
                if (!empty($r['ok'])) {
                    $touched[] = [
                        'key'        => (string)$u['key'],
                        'email'      => (string)($u['email'] ?? ''),
                        'member_id'  => (string)($u['member_id'] ?? ''),
                        'visitor_id' => (string)($u['visitor_id'] ?? ''),
                    ];
                } elseif (!empty($r['skipped'])) {
                    $skipped++;
                } else {
                    $failed++;
                    if (str_starts_with((string)($r['error'] ?? ''), 'not_delivered:')) $notDelivered++;
                }
                if (count($results) < 12) {
                    $results[] = [
                        'key'   => (string)$u['key'],
                        'ok'    => !empty($r['ok']),
                        'mode'  => (string)($r['mode'] ?? ''),
                        'error' => (string)($r['error'] ?? ''),
                    ];
                }
                if ($type === 'add_tag') $tagApplied = true;
            }
        }

        $touchedCount = count($touched);
        $status = $touchedCount > 0 ? 'verifying' : 'failed';
        if ($status !== 'failed') {
            $note = '';
        } elseif ($type === 'notify') {
            $note = '本轮动作是「通知管理员」，不构成对用户的触达，因此触达数为 0；如需真正触达请改用邮件 / 发券 / 打标签。';
        } elseif ($skipped > 0) {
            $note = '本轮 ' . $skipped . ' 人被抑制名单或频控跳过（退订/硬退信/触达上限），按真实触达计 0；这是护栏生效，不是故障。';
        } elseif ($notDelivered > 0) {
            $note = '本轮 ' . $notDelivered . ' 人未真正发出（消息仅落入发件队列，未配置可用邮件通道），按真实触达计 0；配置邮件通道后重跑。';
        } else {
            $note = '没有任何用户被成功触达（检查人群是否缺少可投递邮箱或动作参数）';
        }
        $actionResult = [
            'action_type'              => $type,
            'action_label'             => ulo_action_label($action),
            'audience_label'           => ulo_audience_label($audience),
            'resolved'                 => count($resolved),
            'excluded_already_touched' => $excluded,
            'targeted'                 => count($targets),
            'touched'                  => $touchedCount,
            'failed'                   => $failed,
            'not_delivered'            => $notDelivered,
            'skipped'                  => $skipped,
            'holdout'                  => count($holdout),
            'holdout_pct'              => $holdoutPct,
            'variants'                 => $variantCounts,
            'admin_notified'           => $adminNotified,
            'notified_targets'         => $type === 'notify' ? count($targets) : 0,
            'sample'                   => $results,
            'note'                     => $note,
        ];

        Database::execute(
            "INSERT INTO ul_growth_loop_rounds
             (id, loop_id, round_no, status, audience_count, touched_count, failed_count, converted_count, revenue,
              baseline_rate, rate, goal_event, window_days, started_at, verify_due_at, verified_at,
              touched_json, holdout_count, holdout_json, action_result_json, verify_json, note)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $roundId, $loopId, $roundNo, $status, $audienceCount, $touchedCount, $failed, 0, 0.0,
                0.0, 0.0, $goalEvent, $windowDays, $nowIso, $dueIso, '',
                json_encode($touched, JSON_UNESCAPED_UNICODE),
                count($holdout),
                json_encode($holdout, JSON_UNESCAPED_UNICODE),
                json_encode($actionResult, JSON_UNESCAPED_UNICODE),
                '{}', $note,
            ]
        );
        Database::execute(
            "UPDATE ul_growth_loops SET touched_total = touched_total + ?, updated_at = ? WHERE id = ?",
            [$touchedCount, $nowIso, $loopId]
        );
        if ($tagApplied) ulo_insights_invalidate();

        return [
            'ok'    => $status !== 'failed',
            'error' => $status === 'failed' ? 'all_actions_failed' : '',
            'round' => ulo_loop_round($roundId),
            'loop'  => ulo_loop_get($loopId),
        ];
    }

    /**
     * 放量：用最新数据再跑一轮（可传入扩大后的人群覆盖原筛选）
     *
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    function ulo_loop_scale(string $loopId, array $opts = []): array {
        ulo_ensure();
        $loop = ulo_loop_get($loopId);
        if (!$loop) return ['ok' => false, 'error' => 'loop_not_found', 'message' => 'Loop 不存在'];
        if (($loop['status'] ?? '') !== 'active') return ['ok' => false, 'error' => 'loop_not_active', 'message' => 'Loop 已暂停或归档，请先恢复运行'];
        if (isset($opts['audience']) && is_array($opts['audience'])) {
            $aud = ulo_normalize_audience($opts['audience']);
            if ($aud !== []) {
                Database::execute(
                    "UPDATE ul_growth_loops SET audience_json = ?, updated_at = ? WHERE id = ?",
                    [json_encode($aud, JSON_UNESCAPED_UNICODE), gmdate('Y-m-d\TH:i:s\Z'), $loopId]
                );
                $loop = ulo_loop_get($loopId);
            }
        }
        $r = ulo_loop_run_round($loopId, $opts);
        if (!empty($r['ok'])) {
            Database::execute(
                "UPDATE ul_growth_loops SET scale_count = scale_count + 1, updated_at = ? WHERE id = ?",
                [gmdate('Y-m-d\TH:i:s\Z'), $loopId]
            );
            $r['loop'] = ulo_loop_get($loopId);
        }
        return $r;
    }

    /**
     * 回验一轮：对照真实付费订单 / 行为事件，计算转化率与基线，给出有效/无效结论并写回反馈洞察
     *
     * @return array<string,mixed>
     */
    function ulo_loop_verify(string $roundId, ?int $nowTs = null, bool $force = false): array {
        ulo_ensure();
        $round = ulo_loop_round($roundId);
        if (!$round) return ['ok' => false, 'error' => 'round_not_found'];
        if (($round['status'] ?? '') !== 'verifying') {
            return ['ok' => true, 'already' => true, 'verdict' => (string)$round['status'], 'round' => $round];
        }
        $loop = ulo_loop_get((string)$round['loop_id']);
        if (!$loop) return ['ok' => false, 'error' => 'loop_not_found'];

        $now = $nowTs ?? time();
        $startTs = strtotime((string)$round['started_at']) ?: $now;
        $windowDays = max(1, (int)($round['window_days'] ?? 7));
        $windowLen = $windowDays * 86400;
        $dueTs = strtotime((string)$round['verify_due_at']) ?: ($startTs + $windowLen);
        $windowEnd = min($now, $dueTs);
        $preStart = $startTs - $windowLen;
        $goal = (string)($round['goal_event'] ?? 'purchase');

        $paidOrders = $goal === 'purchase' ? ulo_paid_orders() : [];
        $goalEvents = $goal === 'purchase' ? [] : ulo_goal_events($goal);

        $touched = (array)($round['touched'] ?? []);
        $denom = max(1, count($touched) > 0 ? count($touched) : (int)$round['touched_count']);
        $converted = 0;
        $revenue = 0.0;
        $convertedKeys = [];
        $baselineConverted = 0;

        foreach ($touched as $raw) {
            $u = is_array($raw) ? $raw : ['key' => (string)$raw];
            $cur = ulo_user_converted($u, $goal, $startTs, $windowEnd, $paidOrders, $goalEvents);
            if ($cur['converted']) {
                $converted++;
                $revenue += $cur['revenue'];
                $convertedKeys[] = (string)($u['key'] ?? '');
            }
            $base = ulo_user_converted($u, $goal, $preStart, $startTs - 1, $paidOrders, $goalEvents);
            if ($base['converted']) $baselineConverted++;
        }

        // 内容变体实验：把转化回写到 A/B 分配表，ul_ab_evaluate() 才能给出显著性结论
        if ($convertedKeys && function_exists('ul_ab_record_conversion')) {
            foreach ($convertedKeys as $ck) {
                try { ul_ab_record_conversion('loop_' . (string)$loop['id'], (string)$ck); } catch (\Throwable $e) {}
            }
        }

        $rate = round($converted / $denom, 4);
        $baselineRate = round($baselineConverted / $denom, 4);
        $revenue = round($revenue, 2);

        // 增量对照：本轮留出的对照组（未触达）在同一时间窗内的转化率
        $holdout = (array)($round['holdout'] ?? []);
        $hasHoldout = count($holdout) > 0;
        $holdoutConverted = 0;
        foreach ($holdout as $raw) {
            $hu = is_array($raw) ? $raw : ['key' => (string)$raw];
            $hc = ulo_user_converted($hu, $goal, $startTs, $windowEnd, $paidOrders, $goalEvents);
            if ($hc['converted']) $holdoutConverted++;
        }
        $holdoutRate = $hasHoldout ? round($holdoutConverted / max(1, count($holdout)), 4) : 0.0;

        // 有对照组 → 用增量对照判定；没有 → 回落到历史基线对比（保持既有行为）
        $compareBasis = $hasHoldout ? 'holdout' : 'baseline';
        $compareRate = $hasHoldout ? $holdoutRate : $baselineRate;
        $isEffective = $converted > 0 && $rate > $compareRate;
        $isDue = $force || $now >= $dueTs;

        $status = 'verifying';
        $note = '';
        if ($isEffective) {
            $status = 'effective';
            $note = $hasHoldout
                ? '触达组转化率 ' . round($rate * 100, 1) . '% 高于对照组 ' . round($holdoutRate * 100, 1) . '%，本次触达有增量'
                : '转化率 ' . round($rate * 100, 1) . '% 高于基线 ' . round($baselineRate * 100, 1) . '%，Loop 验证有效';
        } elseif ($isDue) {
            $status = 'ineffective';
            if ($hasHoldout) {
                $note = $converted === 0
                    ? '验证期满触达组无转化（对照组 ' . round($holdoutRate * 100, 1) . '%）'
                    : '触达组 ' . round($rate * 100, 1) . '% 未超过对照组 ' . round($holdoutRate * 100, 1) . '%，没有增量';
            } else {
                $note = $converted === 0
                    ? '验证期满暂无转化（基线 ' . round($baselineRate * 100, 1) . '%）'
                    : '转化率 ' . round($rate * 100, 1) . '% 未超过基线 ' . round($baselineRate * 100, 1) . '%';
            }
        } else {
            $note = '验证进行中：已转化 ' . $converted . ' 人'
                . ($hasHoldout ? '（对照组已转化 ' . $holdoutConverted . ' 人）' : '')
                . '，等待更多数据或窗口到期';
        }

        // C15 最小打开/点击采集：从 mail_stats 拉取本轮邮件真实打开/点击指标
        $openedCount = 0;
        $clickedCount = 0;
        $openRate = 0.0;
        $clickRate = 0.0;
        if (is_file(__DIR__ . '/MailCampaign.php')) {
            require_once __DIR__ . '/MailCampaign.php';
            if (function_exists('mailc_campaign_stats')) {
                try {
                    $ms = mailc_campaign_stats('ulo:' . $roundId, $denom);
                    $openedCount = (int)($ms['opens'] ?? 0);
                    $clickedCount = (int)($ms['clicks'] ?? 0);
                    $openRate = round($openedCount / $denom, 4);
                    $clickRate = round($clickedCount / $denom, 4);
                } catch (\Throwable $e) {}
            }
        }

        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $now);
        $verifyJson = [
            'checked_at'         => $nowIso,
            'converted_count'    => $converted,
            'converted_keys'     => $convertedKeys,
            'baseline_converted' => $baselineConverted,
            'rate'               => $rate,
            'baseline_rate'      => $baselineRate,
            'compare_basis'      => $compareBasis,
            'holdout_count'      => count($holdout),
            'holdout_converted'  => $holdoutConverted,
            'holdout_rate'       => $holdoutRate,
            'opened_count'       => $openedCount,
            'clicked_count'      => $clickedCount,
            'open_rate'          => $openRate,
            'click_rate'         => $clickRate,
            'revenue'            => $revenue,
            'note'               => $note,
        ];

        if ($status === 'verifying') {
            Database::execute(
                "UPDATE ul_growth_loop_rounds SET converted_count = ?, revenue = ?, rate = ?, baseline_rate = ?, holdout_rate = ?, verify_json = ?, note = ? WHERE id = ?",
                [$converted, $revenue, $rate, $baselineRate, $holdoutRate, json_encode($verifyJson, JSON_UNESCAPED_UNICODE), $note, $roundId]
            );
            return ['ok' => true, 'verdict' => 'verifying', 'note' => $note, 'round' => ulo_loop_round($roundId), 'loop' => $loop];
        }

        Database::execute(
            "UPDATE ul_growth_loop_rounds
             SET status = ?, converted_count = ?, revenue = ?, rate = ?, baseline_rate = ?, holdout_rate = ?, verified_at = ?, verify_json = ?, note = ?
             WHERE id = ?",
            [$status, $converted, $revenue, $rate, $baselineRate, $holdoutRate, $nowIso, json_encode($verifyJson, JSON_UNESCAPED_UNICODE), $note, $roundId]
        );
        Database::execute(
            "UPDATE ul_growth_loops
             SET converted_total = converted_total + ?, effective_rounds = effective_rounds + ?, ineffective_rounds = ineffective_rounds + ?,
                 last_verdict = ?, updated_at = ?
             WHERE id = ?",
            [$converted, $status === 'effective' ? 1 : 0, $status === 'ineffective' ? 1 : 0, $status, $nowIso, (string)$loop['id']]
        );

        $freshRound = ulo_loop_round($roundId);
        $freshLoop = ulo_loop_get((string)$loop['id']);
        if ($freshRound && $freshLoop) {
            ulo_write_feedback_insight($freshLoop, $freshRound, $status, $converted, $denom, $rate, $baselineRate, $revenue, $note, $now);
        }

        return [
            'ok'         => true,
            'verdict'    => $status,
            'note'       => $note,
            'round'      => $freshRound,
            'loop'       => $freshLoop,
        ];
    }

    /**
     * 把一轮 Loop 的回验结论写成新的洞察（kind=loop），自动回到 UserLoop 洞察流
     *
     * @param array<string,mixed> $loop
     * @param array<string,mixed> $round
     */
    function ulo_write_feedback_insight(
        array $loop,
        array $round,
        string $status,
        int $converted,
        int $denom,
        float $rate,
        float $baselineRate,
        float $revenue,
        string $note,
        int $nowTs
    ): void {
        $loopName = (string)($loop['name'] ?? 'Loop');
        $roundNo = (int)($round['round_no'] ?? 1);
        $audLabel = ulo_audience_label((array)($loop['audience'] ?? []));
        $goalLabel = ulo_goal_label((string)($loop['goal_event'] ?? 'purchase'));
        $pct = round($rate * 100, 1);
        $bpct = round($baselineRate * 100, 1);

        if ($status === 'effective') {
            $title = "Loop「{$loopName}」第 {$roundNo} 轮有效：转化 {$pct}%";
            $conclusion = "触达 {$denom} 人，转化 {$converted} 人（基线 {$bpct}%），带来 ¥" . number_format($revenue, 2)
                . "。结论「{$loopName}」成立，建议放量：让新流入「{$audLabel}」的人继续进入下一轮，同时保留这条动作。";
        } else {
            $title = "Loop「{$loopName}」第 {$roundNo} 轮未达预期";
            $conclusion = "触达 {$denom} 人，转化 {$converted} 人，未超过基线 {$bpct}%（{$note}）。建议调整动作或换一个人群再跑，不要原样重复。";
        }

        $insight = [
            'id'              => 'loop:' . (string)($round['id'] ?? ''),
            'kind'            => 'loop',
            'origin'          => 'loop',
            'source'          => 'Loop 回验',
            'severity'        => $status === 'effective' ? 'high' : 'medium',
            'title'           => $title,
            'conclusion'      => $conclusion,
            'evidence'        => [
                ['label' => '触达', 'value' => $denom . ' 人'],
                ['label' => '转化', 'value' => $converted . ' 人'],
                ['label' => '转化率', 'value' => $pct . '%'],
                ['label' => '基线', 'value' => $bpct . '%'],
                ['label' => '营收', 'value' => '¥' . number_format($revenue, 2)],
            ],
            'audience'        => (array)($loop['audience'] ?? []),
            'audience_label'  => $audLabel,
            'action'          => (array)($loop['action'] ?? []),
            'action_label'    => ulo_action_label((array)($loop['action'] ?? [])),
            'goal_event'      => (string)($loop['goal_event'] ?? 'purchase'),
            'goal_label'      => $goalLabel,
            'window_days'     => (int)($loop['window_days'] ?? 7),
            'loop_id'         => (string)($loop['id'] ?? ''),
            'round_id'        => (string)($round['id'] ?? ''),
            'verdict'         => $status,
            'updated_at'      => date('Y-m-d H:i:s', $nowTs),
        ];
        ulo_feedback_upsert($insight);

        // 二期 6：UserLoop 回验结论同步回写 inFlow（insights 表），让洞察中心直接看到触达回验结果
        try {
            if (!function_exists('insight_store_upsert') && is_file(__DIR__ . '/InsightStore.php')) {
                require_once __DIR__ . '/InsightStore.php';
            }
            if (function_exists('insight_store_upsert')) {
                $nextAction = $status === 'effective'
                    ? "继续放量「{$loopName}」，覆盖新流入「{$audLabel}」的用户"
                    : "调整「{$loopName}」的动作或更换人群后重试，避免重复无效触达";
                insight_store_upsert([
                    'insight_id'         => 'ulo_round_' . (string)($round['id'] ?? ''),
                    'type'               => 'loop_verification',
                    'title'              => $title,
                    'claim'              => $conclusion,
                    'summary'            => $conclusion,
                    'severity'           => $status === 'effective' ? 'high' : 'medium',
                    'confidence'         => $denom >= 10 ? 0.85 : 0.65,
                    'evidence'           => $insight['evidence'],
                    'actions'            => [['title' => $nextAction, 'loop_id' => (string)($loop['id'] ?? '')]],
                    'recommended_action' => $nextAction,
                    'stage_tags'         => ['userloop', $status],
                    'status'             => $status,
                    'url'                => '/automation?tab=loop',
                ], 'userloop');
            }
        } catch (\Throwable $e) {}
    }

    /** 更新 Loop 状态（active / paused / archived） */
    function ulo_loop_set_status(string $loopId, string $status): bool {
        ulo_ensure();
        if (!in_array($status, ['active', 'paused', 'archived'], true)) return false;
        $loop = ulo_loop_get($loopId);
        if (!$loop) return false;
        Database::execute(
            "UPDATE ul_growth_loops SET status = ?, updated_at = ? WHERE id = ?",
            [$status, gmdate('Y-m-d\TH:i:s\Z'), $loopId]
        );
        return true;
    }

    /**
     * 增长 Loop KPI 汇总（页面与 MCP 共用）
     *
     * @return array{total:int,active:int,paused:int,touched:int,converted:int,effective_rounds:int,ineffective_rounds:int,verifying_rounds:int,total_rounds:int}
     */
    function ulo_loop_stats(): array {
        ulo_ensure();
        $loops = Database::query(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END), 0) AS active,
                    COALESCE(SUM(CASE WHEN status = 'paused' THEN 1 ELSE 0 END), 0) AS paused,
                    COALESCE(SUM(touched_total), 0) AS touched,
                    COALESCE(SUM(converted_total), 0) AS converted,
                    COALESCE(SUM(effective_rounds), 0) AS effective_rounds,
                    COALESCE(SUM(ineffective_rounds), 0) AS ineffective_rounds
             FROM ul_growth_loops WHERE status <> 'archived'"
        );
        $l = $loops[0] ?? [];
        $rounds = Database::query(
            "SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN status = 'verifying' THEN 1 ELSE 0 END), 0) AS verifying FROM ul_growth_loop_rounds"
        );
        $r = $rounds[0] ?? [];
        return [
            'total'              => (int)($l['total'] ?? 0),
            'active'             => (int)($l['active'] ?? 0),
            'paused'             => (int)($l['paused'] ?? 0),
            'touched'            => (int)($l['touched'] ?? 0),
            'converted'          => (int)($l['converted'] ?? 0),
            'effective_rounds'   => (int)($l['effective_rounds'] ?? 0),
            'ineffective_rounds' => (int)($l['ineffective_rounds'] ?? 0),
            'verifying_rounds'   => (int)($r['verifying'] ?? 0),
            'total_rounds'       => (int)($r['total'] ?? 0),
        ];
    }

    /**
     * 定时心跳：刷新洞察 → 回验到期/命中目标的轮次 → 对有效且开启自动放量的 Loop 跑下一轮
     *
     * @return array<string,mixed>
     */
    function ulo_heartbeat(?int $nowTs = null, bool $force = false): array {
        ulo_ensure();
        $now = $nowTs ?? time();
        $res = [
            'insights_refreshed' => false,
            'insights_count'     => 0,
            'checked'            => 0,
            'effective'          => 0,
            'ineffective'        => 0,
            'still_verifying'    => 0,
            'scaled'             => 0,
            'scaled_loops'       => [],
        ];
        try {
            $ins = ulo_insights_refresh(false);
            $res['insights_refreshed'] = true;
            $res['insights_count'] = count($ins);
        } catch (\Throwable $e) {
        }

        $rows = Database::query("SELECT id FROM ul_growth_loop_rounds WHERE status = 'verifying' ORDER BY verify_due_at ASC LIMIT 200");
        foreach ($rows as $r) {
            $res['checked']++;
            $vr = ulo_loop_verify((string)$r['id'], $now, $force);
            $verdict = (string)($vr['verdict'] ?? 'verifying');
            if ($verdict === 'effective') $res['effective']++;
            elseif ($verdict === 'ineffective') $res['ineffective']++;
            else $res['still_verifying']++;
        }

        $loops = Database::query("SELECT * FROM ul_growth_loops WHERE status = 'active' AND auto_scale = 1 LIMIT 50");
        foreach ($loops as $row) {
            $loop = ulo_loop_hydrate($row);
            if ((int)$loop['scale_count'] >= (int)$loop['max_rounds']) continue;
            $latest = ulo_loop_rounds((string)$loop['id'], 1);
            if (!$latest || ($latest[0]['status'] ?? '') !== 'effective') continue;
            $verifyingCount = (int)(Database::query(
                "SELECT COUNT(*) AS n FROM ul_growth_loop_rounds WHERE loop_id = ? AND status = 'verifying'",
                [(string)$loop['id']]
            )[0]['n'] ?? 0);
            if ($verifyingCount > 0) continue;
            $sr = ulo_loop_scale((string)$loop['id'], ['now_ts' => $now, 'operator' => 'heartbeat']);
            if (!empty($sr['ok'])) {
                $res['scaled']++;
                $res['scaled_loops'][] = [
                    'loop_id' => (string)$loop['id'],
                    'round_id' => (string)($sr['round']['id'] ?? ''),
                ];
            }
        }
        return $res;
    }

    /**
     * 手动「立即验证」一个 Loop 下全部待回验轮次
     *
     * @return array<string,mixed>
     */
    function ulo_loop_verify_all(string $loopId, ?int $nowTs = null, bool $force = true): array {
        ulo_ensure();
        $rows = Database::query(
            "SELECT id FROM ul_growth_loop_rounds WHERE loop_id = ? AND status = 'verifying' ORDER BY round_no ASC",
            [$loopId]
        );
        if (!$rows) return ['ok' => false, 'error' => 'no_verifying_round', 'message' => '当前没有待回验的轮次'];
        $out = [];
        foreach ($rows as $r) {
            $out[] = ulo_loop_verify((string)$r['id'], $nowTs, $force);
        }
        return ['ok' => true, 'results' => $out, 'loop' => ulo_loop_get($loopId)];
    }
}
