<?php
declare(strict_types=1);
/**
 * ObjectGraph — 统一「人」对象投影 + 跨模块时间线
 *
 * 解决的问题：画像在 CDP、线索在 CRM、订单在商城、会员在会员系统、学习在课程系统，
 * 各看各的。这里把同一个人在这些模块里的记录解析、合并成一个对象和一条时间线，
 * 让「这个人」成为一等公民——而不是五个模块里五条互不相识的记录。
 *
 * 解析以 email 为主键（跨模块最通用），member_id / visitor_id 为辅；全部只读、防御式。
 */

function og_truthy(array $set): array { return array_values(array_filter(array_keys($set), fn($k) => $k !== '' && $k !== null)); }

/**
 * 解析「人」：输入 uid / email / member_id / 手机号，返回统一身份键集合。
 * @return array|null ['query','name','phone','emails','member_ids','uids','channels']
 */
function og_person(string $id): ?array {
    $id = trim($id);
    if ($id === '') return null;
    $lower = mb_strtolower($id);

    $emails = []; $memberIds = []; $uids = []; $name = ''; $phone = ''; $channels = []; $found = false;

    if (!function_exists('member_get')) require_once __DIR__ . '/MemberSystem.php';
    if (!function_exists('crm_get')) require_once __DIR__ . '/CrmSystem.php';
    if (!class_exists('CdpSystem')) require_once __DIR__ . '/CdpSystem.php';

    // 1) 会员
    $member = member_get($id);
    if (!$member && function_exists('member_find')) { try { $member = member_find($id); } catch (\Throwable $e) {} }
    if ($member) {
        if (!empty($member['id'])) $memberIds[$member['id']] = true;
        if (!empty($member['email'])) $emails[mb_strtolower($member['email'])] = true;
        if (!empty($member['phone'])) $phone = (string)$member['phone'];
        $name = (string)($member['name'] ?? '');
        $channels['member'] = true; $found = true;
    }

    // 2) 输入本身是 email
    if (mb_strpos($id, '@') !== false) $emails[$lower] = true;

    // 3) CRM 线索 / 客户
    try {
        $crm = crm_get();
        foreach ((array)($crm['leads'] ?? []) as $key => $l) {
            $le = mb_strtolower((string)($l['email'] ?? ''));
            $lm = (string)($l['member_id'] ?? '');
            $hit = ($le !== '' && $le === $lower) || ($lm !== '' && isset($memberIds[$lm])) || (($l['id'] ?? '') === $id);
            if (!$hit) continue;
            if ($le !== '') $emails[$le] = true;
            if ($lm !== '') $memberIds[$lm] = true;
            $name = $name ?: (string)($l['name'] ?? '');
            $phone = $phone ?: (string)($l['phone'] ?? '');
            $channels['lead'] = true; $found = true;
        }
        foreach (crm_get_customers() as $c) {
            $ce = mb_strtolower((string)($c['email'] ?? ''));
            $lk = mb_strtolower((string)($c['lead_key'] ?? ''));
            if (($ce !== '' && $ce === $lower) || ($lk !== '' && $lk === $lower) || (isset($emails[$ce]) && $ce !== '')) {
                if ($ce !== '') $emails[$ce] = true;
                $name = $name ?: (string)($c['name'] ?? '');
                $channels['customer'] = true; $found = true;
            }
        }
    } catch (\Throwable $e) {}

    // 4) CDP 画像（按 visitor_id / email 属性 / member_id 属性）
    try {
        foreach (CdpSystem::allProfiles() as $p) {
            $vid = (string)($p['visitor_id'] ?? $p['id'] ?? '');
            $props = (array)($p['properties'] ?? []);
            $pe = mb_strtolower((string)($props['email'] ?? ($p['email'] ?? '')));
            $pm = (string)($props['member_id'] ?? '');
            $hit = ($vid !== '' && $vid === $id) || ($pe !== '' && isset($emails[$pe])) || ($pm !== '' && isset($memberIds[$pm]));
            if (!$hit) continue;
            if ($vid !== '') $uids[$vid] = true;
            if ($pe !== '') $emails[$pe] = true;
            if ($pm !== '') $memberIds[$pm] = true;
            $channels['cdp'] = true; $found = true;
        }
    } catch (\Throwable $e) {}

    // 5) PayFlow（订单 / 权益 / 统一订阅）与 LearnFlow 学籍（即使尚未建 CRM 线索也能精准解析）
    if (class_exists('Database')) {
        $hasTbl = static function (string $t): bool {
            try { return (bool)Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=? LIMIT 1", [$t]); }
            catch (\Throwable $e) { return false; }
        };
        $candEmails = array_values(array_unique(array_merge(array_keys($emails), str_contains($lower, '@') ? [$lower] : [])));
        if ($candEmails) {
            $ph = implode(',', array_fill(0, count($candEmails), '?'));
            if ($hasTbl('pf_orders')) {
                try {
                    $rows = Database::query("SELECT DISTINCT LOWER(email) AS em FROM pf_orders WHERE LOWER(email) IN ({$ph})", $candEmails);
                    foreach ($rows as $r) { if (!empty($r['em'])) { $emails[(string)$r['em']] = true; $channels['payflow'] = true; $found = true; } }
                } catch (\Throwable $e) {}
            }
            if ($hasTbl('pf_entitlements')) {
                try {
                    $rows = Database::query("SELECT DISTINCT LOWER(email) AS em FROM pf_entitlements WHERE LOWER(email) IN ({$ph})", $candEmails);
                    foreach ($rows as $r) { if (!empty($r['em'])) { $emails[(string)$r['em']] = true; $channels['payflow'] = true; $found = true; } }
                } catch (\Throwable $e) {}
            }
            if ($hasTbl('pf_subscriptions')) {
                try {
                    $rows = Database::query("SELECT LOWER(email) AS em, member_id FROM pf_subscriptions WHERE LOWER(email) IN ({$ph})", $candEmails);
                    foreach ($rows as $r) {
                        if (!empty($r['em'])) { $emails[(string)$r['em']] = true; $channels['subscription'] = true; $found = true; }
                        if (!empty($r['member_id'])) $memberIds[(string)$r['member_id']] = true;
                    }
                } catch (\Throwable $e) {}
            }
            if ($hasTbl('lf_enrollments')) {
                try {
                    $rows = Database::query("SELECT DISTINCT LOWER(email) AS em FROM lf_enrollments WHERE LOWER(email) IN ({$ph})", $candEmails);
                    foreach ($rows as $r) { if (!empty($r['em'])) { $emails[(string)$r['em']] = true; $channels['learnflow'] = true; $found = true; } }
                } catch (\Throwable $e) {}
            }
        }
    }

    $emails = og_truthy($emails); $memberIds = og_truthy($memberIds); $uids = og_truthy($uids);
    if (!$found) return null;

    return [
        'query' => $id, 'name' => $name, 'phone' => $phone,
        'emails' => $emails, 'member_ids' => $memberIds, 'uids' => $uids,
        'channels' => array_keys($channels),
        'primary_uid' => $uids[0] ?? '',
    ];
}

/** 这个人当前在系统里的全貌（各模块记录 + 汇总数字） */
function og_summary(array $person): array {
    if (!class_exists('CdpSystem')) require_once __DIR__ . '/CdpSystem.php';
    if (!function_exists('shop_all_orders')) require_once __DIR__ . '/ShopSystem.php';
    if (!function_exists('progress_all')) require_once __DIR__ . '/ProgressSystem.php';

    $out = ['profile' => null, 'lead' => null, 'customer' => null, 'member' => null,
            'orders' => ['count' => 0, 'paid' => 0, 'refunded' => 0, 'total' => 0.0, 'last' => ''],
            'courses' => [], 'sub' => null, 'entitlement' => null, 'enrollments' => [], 'deliveries' => [], 'journeys' => [], 'actions' => []];

    // CDP 画像
    foreach ($person['uids'] as $uid) { $p = CdpSystem::getProfile($uid); if ($p) { $out['profile'] = $p; break; } }
    if (!$out['profile'] && $person['emails']) {
        foreach (CdpSystem::allProfiles() as $p) {
            $pe = mb_strtolower((string)(($p['properties'] ?? [])['email'] ?? ''));
            if ($pe !== '' && in_array($pe, $person['emails'], true)) { $out['profile'] = $p; break; }
        }
    }

    // CRM 线索
    try {
        $crm = crm_get();
        foreach ((array)($crm['leads'] ?? []) as $key => $l) {
            $le = mb_strtolower((string)($l['email'] ?? ''));
            $lm = (string)($l['member_id'] ?? '');
            if (($le !== '' && in_array($le, $person['emails'], true)) || ($lm !== '' && in_array($lm, $person['member_ids'], true))) { $out['lead'] = $l + ['_key' => $key]; break; }
        }
        foreach (crm_get_customers() as $c) {
            $ce = mb_strtolower((string)($c['email'] ?? '')); $lk = mb_strtolower((string)($c['lead_key'] ?? ''));
            if (($ce !== '' && in_array($ce, $person['emails'], true)) || ($lk !== '' && in_array($lk, $person['emails'], true))) { $out['customer'] = $c; break; }
        }
    } catch (\Throwable $e) {}

    // 会员
    foreach ($person['member_ids'] as $mid) { $m = member_get($mid); if ($m) { $out['member'] = $m; break; } }
    if (!$out['member'] && $person['emails'] && function_exists('member_find')) {
        foreach ($person['emails'] as $em) { try { $m = member_find($em); if ($m) { $out['member'] = $m; break; } } catch (\Throwable $e) {} }
    }

    // 订单（PayFlow 真源优先 + 历史商城按订单号严格去重）
    $seenOrders = [];
    try {
        if (class_exists('Database') && Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pf_orders' LIMIT 1") && $person['emails']) {
            $ph = implode(',', array_fill(0, count($person['emails']), '?'));
            foreach (Database::query("SELECT * FROM pf_orders WHERE LOWER(email) IN ({$ph}) ORDER BY created_at DESC", $person['emails']) as $po) {
                $no = (string)$po['order_no'];
                $seenOrders[$no] = true;
                $out['orders']['count']++;
                $st = (string)$po['status'];
                $at = (string)($po['paid_at'] ?: ($po['refunded_at'] ?: $po['created_at']));
                if ($st === 'paid') { $out['orders']['paid']++; $out['orders']['total'] += (float)$po['amount']; }
                elseif ($st === 'refunded') { $out['orders']['refunded']++; }
                if ($at > $out['orders']['last']) $out['orders']['last'] = $at;
            }
        }
    } catch (\Throwable $e) {}
    try {
        foreach (shop_all_orders() as $o) {
            $oid = (string)($o['id'] ?? '');
            if ($oid !== '' && isset($seenOrders[$oid])) continue;
            $om = (string)($o['member_id'] ?? '');
            $oe = mb_strtolower((string)($o['email'] ?? ''));
            if (!(in_array($om, $person['member_ids'], true) || ($oe !== '' && in_array($oe, $person['emails'], true)))) continue;
            $out['orders']['count']++;
            $at = (string)($o['paid_at'] ?? $o['created_at'] ?? '');
            if (($o['status'] ?? '') === 'paid') { $out['orders']['paid']++; $out['orders']['total'] += (float)($o['amount'] ?? 0); }
            elseif (($o['status'] ?? '') === 'refunded') { $out['orders']['refunded']++; }
            if ($at > $out['orders']['last']) $out['orders']['last'] = $at;
        }
    } catch (\Throwable $e) {}
    $out['orders']['total'] = round((float)$out['orders']['total'], 2);

    // PayFlow 权益、虚拟货交付、LearnFlow 学籍、UserLoop 旅程与 AI 行动
    try {
        if (class_exists('Database') && $person['emails']) {
            $hasTbl = static fn(string $t): bool => (bool)Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=? LIMIT 1", [$t]);
            $ph = implode(',', array_fill(0, count($person['emails']), '?'));
            if ($hasTbl('pf_entitlements')) {
                $er = Database::query("SELECT * FROM pf_entitlements WHERE LOWER(email) IN ({$ph}) ORDER BY updated_at DESC LIMIT 1", $person['emails']);
                if ($er) { $er[0]['active'] = !empty($er[0]['active']); $out['entitlement'] = $er[0]; }
            }
            if ($hasTbl('pf_deliveries')) {
                $out['deliveries'] = Database::query("SELECT * FROM pf_deliveries WHERE LOWER(email) IN ({$ph}) ORDER BY created_at DESC LIMIT 20", $person['emails']);
            }
            if ($hasTbl('lf_enrollments')) {
                $out['enrollments'] = Database::query("SELECT * FROM lf_enrollments WHERE LOWER(email) IN ({$ph}) ORDER BY updated_at DESC LIMIT 30", $person['emails']);
            }
            $cids = array_values(array_unique(array_merge($person['emails'], $person['uids'], $person['member_ids'])));
            if ($cids) {
                $cph = implode(',', array_fill(0, count($cids), '?'));
                if ($hasTbl('ul_loops')) {
                    $out['journeys'] = Database::query("SELECT * FROM ul_loops WHERE canonical_id IN ({$cph}) ORDER BY updated_at DESC LIMIT 20", $cids);
                }
                if ($hasTbl('ul_ai_decisions')) {
                    $out['actions'] = Database::query("SELECT * FROM ul_ai_decisions WHERE canonical_id IN ({$cph}) ORDER BY created_at DESC LIMIT 20", $cids);
                }
            }
        }
    } catch (\Throwable $e) {}

    // 课程学习
    try {
        $all = progress_all();
        foreach ($person['member_ids'] as $mid) {
            foreach ((array)($all[$mid] ?? []) as $courseId => $lessons) {
                $done = 0; $total = 0; $lastAt = '';
                foreach ((array)$lessons as $st) { $total++; if (!empty($st['done'])) $done++; if (($st['last_at'] ?? '') > $lastAt) $lastAt = (string)($st['last_at'] ?? ''); }
                $out['courses'][] = ['course_id' => $courseId, 'done' => $done, 'total' => $total, 'last_at' => $lastAt];
            }
        }
    } catch (\Throwable $e) {}

    // 统一订阅（优先统一真源 pf_subscriptions，兼容旧 SubscriptionSystem）
    try {
        if (is_file(__DIR__ . '/PayFlowUnifiedSub.php')) {
            require_once __DIR__ . '/PayFlowUnifiedSub.php';
            $mid0 = $person['member_ids'][0] ?? '';
            $em0 = $person['emails'][0] ?? '';
            $pfSub = pf_sub_find_for_member($mid0, $em0);
            if ($pfSub) $out['sub'] = pf_sub_to_legacy_view($pfSub);
        }
        if (!$out['sub']) {
            if (!function_exists('sub_get_member')) require_once __DIR__ . '/SubscriptionSystem.php';
            foreach ($person['member_ids'] as $mid) { $s = sub_get_member($mid); if ($s) { $out['sub'] = $s; break; } }
        }
    } catch (\Throwable $e) {}

    return $out;
}

/** 统一时间线：把各模块记录合并成一条按时间倒序的事件流 */
function og_timeline(array $person, int $limit = 80): array {
    if (!class_exists('CdpSystem')) require_once __DIR__ . '/CdpSystem.php';
    if (!function_exists('shop_all_orders')) require_once __DIR__ . '/ShopSystem.php';
    if (!function_exists('progress_all')) require_once __DIR__ . '/ProgressSystem.php';

    $ev = [];
    $push = function (string $at, string $type, string $icon, string $title, string $detail = '', string $link = '') use (&$ev) {
        $ts = strtotime($at) ?: 0;
        if ($ts <= 0) return;
        $ev[] = ['ts' => $ts, 'at' => $at, 'type' => $type, 'icon' => $icon, 'title' => $title, 'detail' => $detail, 'link' => $link];
    };

    // 1) CDP 行为事件
    try {
        foreach (CdpSystem::allEvents(3000) as $e) {
            $uid = (string)($e['uid'] ?? '');
            $mid = (string)($e['member_id'] ?? '');
            $props = is_string($e['props'] ?? null) ? (json_decode($e['props'], true) ?: []) : (array)($e['props'] ?? []);
            $pe = mb_strtolower((string)($props['email'] ?? ''));
            $hit = ($uid !== '' && in_array($uid, $person['uids'], true))
                || ($mid !== '' && in_array($mid, $person['member_ids'], true))
                || ($pe !== '' && in_array($pe, $person['emails'], true));
            if (!$hit) continue;
            $detail = trim((string)($e['page'] ?? ''));
            if ($detail === '' && $props) $detail = mb_substr(json_encode($props, JSON_UNESCAPED_UNICODE), 0, 80);
            $push((string)($e['created_at'] ?? ''), '行为', '👣', (string)($e['event'] ?? 'event'), $detail);
        }
    } catch (\Throwable $e) {}

    // 2) 订单（PayFlow 真源优先 + 历史商城按订单号严格去重）
    $seenTlOrders = [];
    try {
        if (class_exists('Database') && Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pf_orders' LIMIT 1") && $person['emails']) {
            $ph = implode(',', array_fill(0, count($person['emails']), '?'));
            foreach (Database::query("SELECT * FROM pf_orders WHERE LOWER(email) IN ({$ph}) ORDER BY created_at DESC LIMIT 50", $person['emails']) as $po) {
                $no = (string)$po['order_no'];
                $seenTlOrders[$no] = true;
                $st = (string)$po['status'];
                $label = $st === 'paid' ? 'PayFlow 支付成功' : ($st === 'refunded' ? 'PayFlow 已退款' : 'PayFlow 创建订单');
                $at = (string)($po['paid_at'] ?: ($po['refunded_at'] ?: $po['created_at']));
                $push($at, '交易', $st === 'refunded' ? '↩' : '💰',
                    $label . '：' . (string)$po['product_slug'],
                    '¥' . number_format((float)$po['amount'], 2) . ' · ' . (string)$po['channel'] . ' · ' . $no,
                    '/commerce?tab=orders');
            }
        }
    } catch (\Throwable $e) {}
    try {
        foreach (shop_all_orders() as $o) {
            $oid = (string)($o['id'] ?? '');
            if ($oid !== '' && isset($seenTlOrders[$oid])) continue;
            $om = (string)($o['member_id'] ?? '');
            $oe = mb_strtolower((string)($o['email'] ?? ''));
            if (!(in_array($om, $person['member_ids'], true) || ($oe !== '' && in_array($oe, $person['emails'], true)))) continue;
            $paid = ($o['status'] ?? '') === 'paid';
            $push((string)($o['paid_at'] ?? $o['created_at'] ?? ''), '交易', '💰',
                ($paid ? '支付成功' : '下单') . '：' . (string)($o['course_title'] ?? $o['goods_title'] ?? '订单'),
                '¥' . number_format((float)($o['amount'] ?? 0), 2) . ' · ' . $oid,
                '/commerce?tab=orders');
        }
    } catch (\Throwable $e) {}

    // 2b) PayFlow 虚拟货交付 / LearnFlow 学籍与训练营打卡 / UserLoop 旅程与 AI 决策
    try {
        if (class_exists('Database') && $person['emails']) {
            $hasTbl = static fn(string $t): bool => (bool)Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=? LIMIT 1", [$t]);
            $ph = implode(',', array_fill(0, count($person['emails']), '?'));
            if ($hasTbl('pf_deliveries')) {
                foreach (Database::query("SELECT * FROM pf_deliveries WHERE LOWER(email) IN ({$ph}) ORDER BY created_at DESC LIMIT 20", $person['emails']) as $dv) {
                    $push((string)$dv['created_at'], '交付', '🔑', '虚拟货发货：' . (string)$dv['product_slug'],
                        'License ' . (string)$dv['license_key'] . ' · 发票 ' . (string)$dv['invoice_no'], '/commerce?tab=deliveries');
                }
            }
            if ($hasTbl('lf_enrollments')) {
                foreach (Database::query("SELECT * FROM lf_enrollments WHERE LOWER(email) IN ({$ph}) ORDER BY updated_at DESC LIMIT 20", $person['emails']) as $en) {
                    $st = (string)($en['status'] ?? 'active');
                    $push((string)($en['updated_at'] ?: $en['created_at']), '学院', '🎓',
                        ($st === 'revoked' ? '撤课：' : '林下学院开课：') . (string)$en['course_slug'],
                        '状态：' . $st . (!empty($en['order_no']) ? ' · 单号 ' . (string)$en['order_no'] : ''), '/manage-courses?tab=enrollments');
                }
            }
            if ($hasTbl('lf_checkins')) {
                foreach (Database::query("SELECT * FROM lf_checkins WHERE LOWER(email) IN ({$ph}) ORDER BY created_at DESC LIMIT 20", $person['emails']) as $ck) {
                    $push((string)$ck['created_at'], '学院', '✅', '训练营第 ' . (int)($ck['day_no'] ?? 1) . ' 天打卡',
                        mb_substr((string)($ck['content'] ?? ''), 0, 80), '/manage-courses?tab=camps');
                }
            }
            $cids = array_values(array_unique(array_merge($person['emails'], $person['uids'], $person['member_ids'])));
            if ($cids) {
                $cph = implode(',', array_fill(0, count($cids), '?'));
                if ($hasTbl('ul_loops')) {
                    foreach (Database::query("SELECT * FROM ul_loops WHERE canonical_id IN ({$cph}) ORDER BY updated_at DESC LIMIT 20", $cids) as $lp) {
                        $push((string)($lp['updated_at'] ?: $lp['created_at']), '旅程', '🧭',
                            'UserLoop 旅程：' . (string)($lp['stage'] ?? '') . ' → ' . (string)($lp['goal_event'] ?? ''),
                            '状态：' . (string)($lp['status'] ?? ''), '/automation?tab=loops');
                    }
                }
                if ($hasTbl('ul_ai_decisions')) {
                    foreach (Database::query("SELECT * FROM ul_ai_decisions WHERE canonical_id IN ({$cph}) ORDER BY created_at DESC LIMIT 20", $cids) as $dc) {
                        $payload = json_decode((string)($dc['payload_json'] ?? '{}'), true);
                        $subj = is_array($payload) ? (string)($payload['subject'] ?? '') : '';
                        $push((string)($dc['updated_at'] ?: $dc['created_at']), 'AI 行动', '🤖',
                            'AI 提案：' . ($subj !== '' ? $subj : (string)($dc['action_type'] ?? '')),
                            '渠道：' . (string)($dc['channel'] ?? '') . ' · 状态：' . (string)($dc['status'] ?? ''), '/automation?tab=approvals');
                    }
                }
            }
        }
    } catch (\Throwable $e) {}

    // 3) CRM 线索创建 + 跟进
    try {
        $crm = crm_get();
        foreach ((array)($crm['leads'] ?? []) as $l) {
            $le = mb_strtolower((string)($l['email'] ?? ''));
            $lm = (string)($l['member_id'] ?? '');
            if (!(($le !== '' && in_array($le, $person['emails'], true)) || ($lm !== '' && in_array($lm, $person['member_ids'], true)))) continue;
            $push((string)($l['created_at'] ?? ''), '线索', '🎯', '进入线索池', '阶段：' . (string)($l['stage'] ?? 'new'), '/crm');
            foreach ((array)($l['follow_ups'] ?? []) as $f) {
                $push((string)($f['time'] ?? ''), '跟进', '📞', '跟进记录', (string)($f['content'] ?? ''), '/crm?tab=pipeline');
            }
        }
    } catch (\Throwable $e) {}

    // 4) 课程学习（每门课取最近一次）
    try {
        $all = progress_all();
        $courses = json_read(DATA_DIR . '/courses/index.json');
        $cname = [];
        foreach ($courses as $c) $cname[(string)($c['id'] ?? '')] = (string)($c['title'] ?? '');
        foreach ($person['member_ids'] as $mid) {
            foreach ((array)($all[$mid] ?? []) as $courseId => $lessons) {
                $done = 0; $total = 0; $lastAt = '';
                foreach ((array)$lessons as $st) { $total++; if (!empty($st['done'])) $done++; if (($st['last_at'] ?? '') > $lastAt) $lastAt = (string)($st['last_at'] ?? ''); }
                $push($lastAt, '学习', '📚', '学习《' . ($cname[$courseId] ?? $courseId) . '》', "{$done}/{$total} 节完成", '/manage-courses');
            }
        }
    } catch (\Throwable $e) {}

    // 5) 评论
    try {
        foreach ((array)json_read(DATA_DIR . '/comments.json') as $c) {
            $cm = (string)($c['member_id'] ?? '');
            if ($cm === '' || !in_array($cm, $person['member_ids'], true)) continue;
            $push((string)($c['created_at'] ?? ''), '社区', '💬', '发表评论', mb_substr((string)($c['content'] ?? ''), 0, 80));
        }
    } catch (\Throwable $e) {}

    usort($ev, fn($a, $b) => $b['ts'] <=> $a['ts']);
    return array_slice($ev, 0, $limit);
}
