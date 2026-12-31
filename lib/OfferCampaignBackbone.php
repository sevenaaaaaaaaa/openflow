<?php
declare(strict_types=1);
/**
 * OfferCampaignBackbone —— 统一「Offer 全品类商品权益包 + Campaign 增长战役」双核心业务实体（Step 1）
 *
 * 定位：OpenFlow 不是单一卖课工具，而是综合变现与增长操作系统。
 *   1. of_offers（统一商品权益包）：
 *      一个 Offer 可任意组合以下变现权益（多态 entitlements_json）：
 *        - course           : 课程 / 训练营学籍（自动触发 LearnFlow lf_enroll / lf_revoke）
 *        - membership       : 会员等级 / 周期订阅（自动写 pf_entitlements + 可选建 pf_subscriptions）
 *        - digital_download : 数字产品 / 模板 / 授权码 / 卡密（自动签发 pf_deliveries）
 *        - consultation     : 1v1 咨询 / 陪跑次数额度（落盘 of_offer_grants）
 *        - community_group  : 专属圈子 / 直播门票权限（落盘 of_offer_grants）
 *        - physical_good    : 实体商品待履约发货（落盘 of_offer_grants）
 *      支付成交后由 of_offer_fulfill_order() 统一履约发放全部权益；退款时由 of_offer_revoke_order() 对称撤权。
 *
 *   2. of_campaigns（统一增长战役）：
 *      将「目标 → MFlow 内容/选题 → WebsFlow 落地页 → UserLoop 人群分群 → Offer 权益包 → PayFlow 订单 → 佣金裂变」
 *      挂在同一张战役脊梁下，彻底告别跨模块手工核对 slug；提供实时单战役漏斗与 P&L 战报 of_campaign_scoreboard()。
 */

require_once __DIR__ . '/Database.php';

if (!defined('OF_OFFER_CATEGORIES')) {
    define('OF_OFFER_CATEGORIES', [
        'bundle'       => '综合权益组合包',
        'course'       => '课程 / 训练营',
        'membership'   => '会员 / 周期订阅',
        'digital'      => '数字产品 / 模板 / License',
        'consultation' => '1v1 咨询 / 陪跑服务',
        'community'    => '社群圈子 / 直播门票',
        'physical'     => '实体商品',
    ]);
}

if (!defined('OF_ENTITLEMENT_TYPES')) {
    define('OF_ENTITLEMENT_TYPES', [
        'course'           => '课程 / 训练营学籍',
        'membership'       => '会员等级 / 订阅',
        'digital_download' => '数字交付 / License',
        'consultation'     => '咨询 / 陪跑额度',
        'community_group'  => '专属社群 / 门票',
        'physical_good'    => '实体履约发货',
    ]);
}

if (!function_exists('of_backbone_ensure')) {

    /**
     * 确保 of_offers / of_offer_grants / of_campaigns 三张核心脊梁表存在（按 PDO 实例缓存）
     */
    function of_backbone_ensure(): void {
        static $readyConnId = 0;
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec("CREATE TABLE IF NOT EXISTS of_offers (
            id                TEXT PRIMARY KEY,
            slug              TEXT NOT NULL UNIQUE,
            title             TEXT NOT NULL,
            subtitle          TEXT NOT NULL DEFAULT '',
            category          TEXT NOT NULL DEFAULT 'bundle',
            price             REAL NOT NULL DEFAULT 0,
            currency          TEXT NOT NULL DEFAULT 'CNY',
            billing_mode      TEXT NOT NULL DEFAULT 'one_time',
            billing_days      INTEGER NOT NULL DEFAULT 30,
            entitlements_json TEXT NOT NULL DEFAULT '[]',
            commission_rate   REAL NOT NULL DEFAULT 0.20,
            freeze_days       INTEGER NOT NULL DEFAULT 14,
            status            TEXT NOT NULL DEFAULT 'active',
            meta_json         TEXT NOT NULL DEFAULT '{}',
            created_at        TEXT NOT NULL DEFAULT '',
            updated_at        TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_of_offers_status ON of_offers(status, category)");

        $conn->exec("CREATE TABLE IF NOT EXISTS of_offer_grants (
            id                 TEXT PRIMARY KEY,
            offer_id           TEXT NOT NULL DEFAULT '',
            campaign_id        TEXT NOT NULL DEFAULT '',
            order_no           TEXT NOT NULL DEFAULT '',
            email              TEXT NOT NULL DEFAULT '',
            entitlement_type   TEXT NOT NULL DEFAULT '',
            entitlement_target TEXT NOT NULL DEFAULT '',
            status             TEXT NOT NULL DEFAULT 'active',
            payload_json       TEXT NOT NULL DEFAULT '{}',
            granted_at         TEXT NOT NULL DEFAULT '',
            revoked_at         TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_of_grants_order ON of_offer_grants(order_no)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_of_grants_email ON of_offer_grants(email, status)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_of_grants_offer ON of_offer_grants(offer_id, status)");

        $conn->exec("CREATE TABLE IF NOT EXISTS of_campaigns (
            id                    TEXT PRIMARY KEY,
            slug                  TEXT NOT NULL UNIQUE,
            title                 TEXT NOT NULL,
            goal_text             TEXT NOT NULL DEFAULT '',
            status                TEXT NOT NULL DEFAULT 'active',
            offer_ids_json        TEXT NOT NULL DEFAULT '[]',
            mflow_task_ids_json   TEXT NOT NULL DEFAULT '[]',
            landing_page_ids_json TEXT NOT NULL DEFAULT '[]',
            segment_query         TEXT NOT NULL DEFAULT '',
            utm_campaign          TEXT NOT NULL DEFAULT '',
            target_revenue        REAL NOT NULL DEFAULT 0,
            target_orders         INTEGER NOT NULL DEFAULT 0,
            start_date            TEXT NOT NULL DEFAULT '',
            end_date              TEXT NOT NULL DEFAULT '',
            owner                 TEXT NOT NULL DEFAULT 'admin',
            created_at            TEXT NOT NULL DEFAULT '',
            updated_at            TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_of_campaigns_status ON of_campaigns(status, updated_at)");

        $readyConnId = $cid;
    }

    /** @return array<string,mixed> */
    function of_offer_hydrate(array $row): array {
        $ents = json_decode((string)($row['entitlements_json'] ?? '[]'), true);
        $meta = json_decode((string)($row['meta_json'] ?? '{}'), true);
        return [
            'id'              => (string)($row['id'] ?? ''),
            'slug'            => (string)($row['slug'] ?? ''),
            'title'           => (string)($row['title'] ?? ''),
            'subtitle'        => (string)($row['subtitle'] ?? ''),
            'category'        => (string)($row['category'] ?? 'bundle'),
            'price'           => round((float)($row['price'] ?? 0), 2),
            'currency'        => (string)($row['currency'] ?? 'CNY'),
            'billing_mode'    => (string)($row['billing_mode'] ?? 'one_time'),
            'billing_days'    => (int)($row['billing_days'] ?? 30),
            'entitlements'    => is_array($ents) ? array_values($ents) : [],
            'commission_rate' => round((float)($row['commission_rate'] ?? 0.20), 4),
            'freeze_days'     => (int)($row['freeze_days'] ?? 14),
            'status'          => (string)($row['status'] ?? 'active'),
            'meta'            => is_array($meta) ? $meta : [],
            'created_at'      => (string)($row['created_at'] ?? ''),
            'updated_at'      => (string)($row['updated_at'] ?? ''),
        ];
    }

    /** @return array<string,mixed> */
    function of_campaign_hydrate(array $row): array {
        $dec = static function ($raw): array {
            $v = json_decode((string)$raw, true);
            return is_array($v) ? array_values(array_unique(array_filter(array_map('strval', $v)))) : [];
        };
        return [
            'id'               => (string)($row['id'] ?? ''),
            'slug'             => (string)($row['slug'] ?? ''),
            'title'            => (string)($row['title'] ?? ''),
            'goal_text'        => (string)($row['goal_text'] ?? ''),
            'status'           => (string)($row['status'] ?? 'active'),
            'offer_ids'        => $dec($row['offer_ids_json'] ?? '[]'),
            'mflow_task_ids'   => $dec($row['mflow_task_ids_json'] ?? '[]'),
            'landing_page_ids' => $dec($row['landing_page_ids_json'] ?? '[]'),
            'segment_query'    => (string)($row['segment_query'] ?? ''),
            'utm_campaign'     => (string)($row['utm_campaign'] ?? ''),
            'target_revenue'   => round((float)($row['target_revenue'] ?? 0), 2),
            'target_orders'    => (int)($row['target_orders'] ?? 0),
            'start_date'       => (string)($row['start_date'] ?? ''),
            'end_date'         => (string)($row['end_date'] ?? ''),
            'owner'            => (string)($row['owner'] ?? 'admin'),
            'created_at'       => (string)($row['created_at'] ?? ''),
            'updated_at'       => (string)($row['updated_at'] ?? ''),
        ];
    }

    /** 规范化多态权益项数组 */
    function of_normalize_entitlements(array $raw): array {
        $out = [];
        foreach ($raw as $e) {
            if (!is_array($e)) continue;
            $type = strtolower(trim((string)($e['type'] ?? '')));
            if (!isset(OF_ENTITLEMENT_TYPES[$type])) continue;
            $target = trim((string)($e['target'] ?? ($e['slug'] ?? ($e['course_slug'] ?? ($e['level'] ?? ($e['asset_id'] ?? ($e['sku'] ?? ($e['group'] ?? ''))))))));
            if ($target === '') $target = $type . '_default';
            $item = [
                'type'   => $type,
                'target' => $target,
                'label'  => trim((string)($e['label'] ?? (OF_ENTITLEMENT_TYPES[$type] . ': ' . $target))),
            ];
            if (isset($e['days'])) $item['days'] = max(1, (int)$e['days']);
            if (isset($e['sessions'])) $item['sessions'] = max(1, (int)$e['sessions']);
            if (isset($e['level'])) $item['level'] = trim((string)$e['level']);
            if (isset($e['download_path'])) $item['download_path'] = trim((string)$e['download_path']);
            $out[] = $item;
        }
        return $out;
    }

    /**
     * 创建或更新统一全品类 Offer（商品权益包）
     *
     * @param array<string,mixed> $in
     * @return array{ok:bool,offer?:array<string,mixed>,error?:string}
     */
    function of_offer_save(array $in): array {
        of_backbone_ensure();
        $title = trim((string)($in['title'] ?? ''));
        $slug = strtolower(trim((string)($in['slug'] ?? '')));
        $slug = preg_replace('/[^a-z0-9_-]/', '-', $slug) ?? '';
        $slug = trim(preg_replace('/-+/', '-', $slug) ?? '', '-');
        if ($title === '' && $slug === '') {
            return ['ok' => false, 'error' => '请填写 Offer 名称或 Slug'];
        }
        if ($slug === '') {
            $slug = 'offer-' . substr(hash('sha256', $title), 0, 8);
        }
        if ($title === '') $title = $slug;

        $existing = of_offer_get($slug) ?? (!empty($in['id']) ? of_offer_get((string)$in['id']) : null);
        $id = $existing ? (string)$existing['id'] : (trim((string)($in['id'] ?? '')) ?: ('offer_' . substr(hash('sha256', $slug), 0, 10)));

        $category = strtolower(trim((string)($in['category'] ?? ($existing['category'] ?? 'bundle'))));
        if (!isset(OF_OFFER_CATEGORIES[$category])) $category = 'bundle';
        $price = array_key_exists('price', $in) ? max(0.0, round((float)$in['price'], 2)) : (float)($existing['price'] ?? 0);
        $currency = strtoupper(trim((string)($in['currency'] ?? ($existing['currency'] ?? 'CNY')))) ?: 'CNY';
        $billingMode = in_array((string)($in['billing_mode'] ?? ($existing['billing_mode'] ?? 'one_time')), ['one_time', 'subscription'], true)
            ? (string)($in['billing_mode'] ?? ($existing['billing_mode'] ?? 'one_time'))
            : 'one_time';
        $billingDays = max(1, (int)($in['billing_days'] ?? ($existing['billing_days'] ?? 30)));
        $commRate = array_key_exists('commission_rate', $in)
            ? max(0.0, min(0.80, round((float)$in['commission_rate'], 4)))
            : (float)($existing['commission_rate'] ?? 0.20);
        $freezeDays = max(0, (int)($in['freeze_days'] ?? ($existing['freeze_days'] ?? 14)));
        $status = in_array((string)($in['status'] ?? ($existing['status'] ?? 'active')), ['active', 'draft', 'archived'], true)
            ? (string)($in['status'] ?? ($existing['status'] ?? 'active'))
            : 'active';

        $ents = array_key_exists('entitlements', $in) && is_array($in['entitlements'])
            ? of_normalize_entitlements($in['entitlements'])
            : ($existing['entitlements'] ?? []);
        if (!$ents) {
            // 按品类自动补齐默认主权益，确保所有品类下单即有可追踪履约
            $defaultType = match ($category) {
                'course'       => 'course',
                'membership'   => 'membership',
                'digital'      => 'digital_download',
                'consultation' => 'consultation',
                'community'    => 'community_group',
                'physical'     => 'physical_good',
                default        => 'membership',
            };
            $ents = [['type' => $defaultType, 'target' => $slug, 'label' => $title]];
        }
        $meta = is_array($in['meta'] ?? null) ? $in['meta'] : ($existing['meta'] ?? []);
        $now = date('c');
        $createdAt = $existing ? (string)$existing['created_at'] : $now;

        Database::execute(
            "INSERT OR REPLACE INTO of_offers
             (id, slug, title, subtitle, category, price, currency, billing_mode, billing_days, entitlements_json, commission_rate, freeze_days, status, meta_json, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $id, $slug, $title, trim((string)($in['subtitle'] ?? ($existing['subtitle'] ?? ''))),
                $category, $price, $currency, $billingMode, $billingDays,
                json_encode($ents, JSON_UNESCAPED_UNICODE),
                $commRate, $freezeDays, $status,
                json_encode($meta, JSON_UNESCAPED_UNICODE),
                $createdAt, $now,
            ]
        );
        return ['ok' => true, 'offer' => of_offer_get($id) ?? []];
    }

    /** @return array<string,mixed>|null */
    function of_offer_get(string $idOrSlug): ?array {
        of_backbone_ensure();
        $k = trim($idOrSlug);
        if ($k === '') return null;
        $rows = Database::query("SELECT * FROM of_offers WHERE id = ? OR slug = ? LIMIT 1", [$k, $k]);
        return $rows ? of_offer_hydrate($rows[0]) : null;
    }

    /** @return list<array<string,mixed>> */
    function of_offer_list(array $filters = [], int $limit = 100): array {
        of_backbone_ensure();
        $where = [];
        $params = [];
        if (!empty($filters['status'])) {
            $where[] = 'status = ?';
            $params[] = (string)$filters['status'];
        }
        if (!empty($filters['category'])) {
            $where[] = 'category = ?';
            $params[] = (string)$filters['category'];
        }
        $sql = "SELECT * FROM of_offers" . ($where ? (' WHERE ' . implode(' AND ', $where)) : '') . " ORDER BY updated_at DESC LIMIT " . max(1, min(500, $limit));
        return array_map('of_offer_hydrate', Database::query($sql, $params));
    }

    /**
     * 统一全品类收款下单入口：按 Offer 自动解析价格、货币、分佣比例与战役绑定，写入 PayFlow 权威订单表
     *
     * @param array<string,mixed> $opts campaign_id, channel, coupon_code, ref_code, auto_paid(bool)
     * @return array<string,mixed>
     */
    function of_offer_checkout_order(string $offerIdOrSlug, string $email, array $opts = []): array {
        of_backbone_ensure();
        $offer = of_offer_get($offerIdOrSlug);
        if (!$offer) {
            return ['ok' => false, 'error' => 'offer_not_found'];
        }
        if ($offer['status'] === 'archived') {
            return ['ok' => false, 'error' => 'offer_archived'];
        }
        require_once __DIR__ . '/PayFlowCommerce.php';

        $campaignId = trim((string)($opts['campaign_id'] ?? ''));
        if ($campaignId !== '') {
            $c = of_campaign_get($campaignId);
            if ($c) $campaignId = (string)$c['id'];
        }

        $ordIn = [
            'email'           => strtolower(trim($email)),
            'product_slug'    => (string)$offer['slug'],
            'offer_id'        => (string)$offer['id'],
            'campaign_id'     => $campaignId,
            'amount'          => isset($opts['amount']) ? (float)$opts['amount'] : (float)$offer['price'],
            'currency'        => (string)$offer['currency'],
            'channel'         => (string)($opts['channel'] ?? 'manual'),
            'coupon_code'     => (string)($opts['coupon_code'] ?? ''),
            'ref_code'        => (string)($opts['ref_code'] ?? ''),
            'delivery_type'   => $offer['category'] === 'digital' ? 'download' : 'license',
            'commission_rate' => (float)$offer['commission_rate'],
            'freeze_days'     => (int)$offer['freeze_days'],
        ];
        $res = pf_order_create($ordIn);
        if (empty($res['ok'])) return $res;

        if (!empty($opts['auto_paid']) && (($res['order']['status'] ?? '') === 'pending')) {
            $paid = pf_order_mark_paid((string)$res['order']['order_no'], [
                'commission_rate' => (float)$offer['commission_rate'],
                'freeze_days'     => (int)$offer['freeze_days'],
            ]);
            if (!empty($paid['ok'])) {
                $paid['offer'] = $offer;
                return $paid;
            }
        }
        $res['offer'] = $offer;
        return $res;
    }

    /**
     * 订单支付成交后自动执行全品类多态权益履约（挂载在 pf_fulfill_order() 内部）
     *
     * @param array<string,mixed> $order
     * @return array{ok:bool,offer_id:string,grants:list<array<string,mixed>>}
     */
    function of_offer_fulfill_order(array $order, array $opts = []): array {
        of_backbone_ensure();
        $offerKey = trim((string)($order['offer_id'] ?? '')) ?: trim((string)($order['product_slug'] ?? ''));
        if ($offerKey === '') {
            return ['ok' => true, 'offer_id' => '', 'grants' => []];
        }
        $offer = of_offer_get($offerKey);
        if (!$offer) {
            return ['ok' => true, 'offer_id' => '', 'grants' => []];
        }

        $email = strtolower(trim((string)($order['email'] ?? '')));
        $orderNo = (string)($order['order_no'] ?? '');
        $campaignId = (string)($order['campaign_id'] ?? '');
        $now = date('c');
        $grants = [];

        foreach ($offer['entitlements'] as $idx => $ent) {
            $type = (string)($ent['type'] ?? '');
            $target = (string)($ent['target'] ?? '');
            if ($type === '' || $email === '') continue;

            $grantId = 'gr_' . substr(hash('sha256', $orderNo . '|' . $type . '|' . $target . '|' . $idx), 0, 12);
            $detail = $ent;

            if ($type === 'course') {
                // 自动开课（LearnFlowAcademy）
                try {
                    if (!function_exists('lf_enrollment_upsert')) require_once __DIR__ . '/LearnFlowAcademy.php';
                    $en = lf_enrollment_upsert($email, $target, 'active', [
                        'order_no' => $orderNo,
                        'product'  => (string)$offer['slug'],
                        'source'   => 'offer:' . $offer['id'],
                    ]);
                    $detail['learnflow'] = !empty($en['ok']) ? 'enrolled' : (string)($en['error'] ?? 'failed');
                } catch (\Throwable $e) {
                    $detail['learnflow'] = 'error:' . $e->getMessage();
                }
            } elseif ($type === 'membership') {
                // 会员升级 / 周期订阅（先建订阅再写权威权益等级，避免 pf_subscription_create 默认 pro 覆盖 vip）
                $level = (string)($ent['level'] ?? ($target ?: 'pro'));
                $days = max(1, (int)($ent['days'] ?? $offer['billing_days'] ?? 30));
                $expIso = gmdate('Y-m-d\TH:i:s\Z', time() + $days * 86400);
                if ($offer['billing_mode'] === 'subscription' && function_exists('pf_subscription_create')) {
                    $subId = 'sub_' . substr(hash('sha256', $email . '|' . $offer['slug']), 0, 10);
                    $existingSub = Database::query("SELECT id FROM pf_subscriptions WHERE id = ? LIMIT 1", [$subId]);
                    if (!$existingSub) {
                        pf_subscription_create([
                            'id'           => $subId,
                            'email'        => $email,
                            'product_slug' => (string)$offer['slug'],
                            'plan_days'    => $days,
                            'amount'       => (float)$offer['price'],
                            'channel'      => (string)($order['channel'] ?? 'manual'),
                            'source'       => 'offer:' . $offer['id'],
                        ]);
                    }
                    $detail['subscription_id'] = $subId;
                }
                if (function_exists('pf_entitlement_put')) {
                    pf_entitlement_put([
                        'email'      => $email,
                        'active'     => true,
                        'level'      => $level,
                        'product'    => (string)$offer['slug'],
                        'order_no'   => $orderNo,
                        'last_event' => 'offer.fulfilled',
                        'expires_at' => $expIso,
                        'updated_at' => $now,
                    ]);
                }
                $detail['expires_at'] = $expIso;
            } elseif ($type === 'digital_download') {
                $detail['delivery_mode'] = 'signed_download_and_license';
            } elseif ($type === 'consultation') {
                $detail['credits_granted'] = max(1, (int)($ent['sessions'] ?? 1));
            } elseif ($type === 'community_group') {
                $detail['circle_access'] = $target;
            } elseif ($type === 'physical_good') {
                $detail['fulfillment_status'] = 'pending_shipment';
            }

            Database::execute(
                "INSERT OR REPLACE INTO of_offer_grants
                 (id, offer_id, campaign_id, order_no, email, entitlement_type, entitlement_target, status, payload_json, granted_at, revoked_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?)",
                [
                    $grantId, (string)$offer['id'], $campaignId, $orderNo, $email,
                    $type, $target, 'active', json_encode($detail, JSON_UNESCAPED_UNICODE), $now, '',
                ]
            );
            $grants[] = [
                'id'     => $grantId,
                'type'   => $type,
                'target' => $target,
                'status' => 'active',
                'detail' => $detail,
            ];
        }

        if (class_exists('EventBus') && $grants) {
            EventBus::publish('offer.fulfilled', [
                'offer_id'    => (string)$offer['id'],
                'offer_slug'  => (string)$offer['slug'],
                'campaign_id' => $campaignId,
                'order_no'    => $orderNo,
                'email'       => $email,
                'grants'      => $grants,
            ], 'core:offer-backbone', 'offer_fulfill:' . $orderNo);
        }

        return ['ok' => true, 'offer_id' => (string)$offer['id'], 'grants' => $grants];
    }

    /**
     * 订单退款后对称撤销该订单关联的所有多态权益（挂载在 pf_revoke_order() 内部）
     *
     * @param array<string,mixed> $order
     * @return array{ok:bool,revoked_count:int}
     */
    function of_offer_revoke_order(array $order, string $reason = ''): array {
        of_backbone_ensure();
        $orderNo = (string)($order['order_no'] ?? '');
        $email = strtolower(trim((string)($order['email'] ?? '')));
        if ($orderNo === '') return ['ok' => true, 'revoked_count' => 0];

        $rows = Database::query("SELECT * FROM of_offer_grants WHERE order_no = ? AND status = 'active'", [$orderNo]);
        $now = date('c');
        $cnt = 0;
        foreach ($rows as $r) {
            $payload = json_decode((string)($r['payload_json'] ?? '{}'), true);
            if (!is_array($payload)) $payload = [];
            if ((string)$r['entitlement_type'] === 'course' && $email !== '') {
                try {
                    if (!function_exists('lf_enrollment_upsert')) require_once __DIR__ . '/LearnFlowAcademy.php';
                    if (function_exists('lf_enrollment_upsert')) {
                        lf_enrollment_upsert($email, (string)$r['entitlement_target'], 'revoked', [
                            'order_no' => $orderNo,
                            'source'   => $reason ?: 'order_refunded',
                        ]);
                    }
                } catch (\Throwable $e) {}
            } elseif ((string)$r['entitlement_type'] === 'membership') {
                // 退款联动：对称取消关联订阅，防止退款后继续自动续费
                $subId = trim((string)($payload['subscription_id'] ?? ''));
                if ($subId !== '') {
                    try {
                        Database::execute(
                            "UPDATE pf_subscriptions SET status = 'cancelled', auto_renew = 0, cancel_at = ?, cancel_reason = ?, updated_at = ?
                             WHERE id = ? AND status IN ('active','past_due','grace','pending_cancel')",
                            [$now, $reason !== '' ? ('refund:' . $reason) : 'order_refunded', $now, $subId]
                        );
                    } catch (\Throwable $e) {}
                }
            } elseif ((string)$r['entitlement_type'] === 'physical_good') {
                // 实体货未签收前退款 → 自动取消发货状态
                $curShip = (string)($payload['fulfillment_status'] ?? 'pending_shipment');
                if ($curShip !== 'delivered' && $curShip !== 'cancelled') {
                    $payload['fulfillment_status'] = 'cancelled';
                    $payload['cancelled_at'] = $now;
                    $payload['cancel_reason'] = $reason ?: 'order_refunded';
                    $hist = is_array($payload['history'] ?? null) ? $payload['history'] : [];
                    $hist[] = ['from' => $curShip, 'to' => 'cancelled', 'at' => $now, 'note' => $reason ?: 'order_refunded'];
                    $payload['history'] = $hist;
                    Database::execute("UPDATE of_offer_grants SET payload_json = ? WHERE id = ?", [json_encode($payload, JSON_UNESCAPED_UNICODE), (string)$r['id']]);
                }
            }
            Database::execute("UPDATE of_offer_grants SET status = 'revoked', revoked_at = ? WHERE id = ?", [$now, (string)$r['id']]);
            $cnt++;
        }
        return ['ok' => true, 'revoked_count' => $cnt];
    }

    /**
     * 二期 9：实体商品发货状态机合法流转表（pending_shipment → packed → shipped → delivered / cancelled）。
     *
     * @return array<string,list<string>>
     */
    function of_physical_shipment_transitions(): array {
        return [
            'pending_shipment' => ['packed', 'shipped', 'cancelled'],
            'packed'           => ['shipped', 'cancelled'],
            'shipped'          => ['delivered'],
            'delivered'        => [],
            'cancelled'        => [],
        ];
    }

    /**
     * 推进实体商品 Offer 履约记录的发货状态机（带状态合法性校验、物流单号留痕与 shipments 表同步）。
     *
     * @param array<string,mixed> $meta carrier / tracking_no / note / operator
     * @return array<string,mixed>
     */
    function of_physical_shipment_transition(string $grantId, string $nextStatus, array $meta = []): array {
        of_backbone_ensure();
        $grantId = trim($grantId);
        $nextStatus = strtolower(trim($nextStatus));
        $rows = Database::query("SELECT * FROM of_offer_grants WHERE id = ? LIMIT 1", [$grantId]);
        if (!$rows) return ['ok' => false, 'error' => 'grant_not_found'];
        $g = $rows[0];
        if ((string)($g['entitlement_type'] ?? '') !== 'physical_good') {
            return ['ok' => false, 'error' => 'not_physical_good'];
        }
        $payload = json_decode((string)($g['payload_json'] ?? '{}'), true);
        if (!is_array($payload)) $payload = [];
        $cur = (string)($payload['fulfillment_status'] ?? 'pending_shipment');
        $allowed = of_physical_shipment_transitions()[$cur] ?? [];
        if (!in_array($nextStatus, $allowed, true)) {
            return ['ok' => false, 'error' => 'invalid_shipment_transition', 'from' => $cur, 'to' => $nextStatus, 'allowed' => $allowed];
        }

        $carrier = trim((string)($meta['carrier'] ?? ($payload['carrier'] ?? '')));
        $trackingNo = trim((string)($meta['tracking_no'] ?? ($payload['tracking_no'] ?? '')));
        if ($nextStatus === 'shipped' && $trackingNo === '') {
            return ['ok' => false, 'error' => 'tracking_no_required'];
        }

        $now = date('c');
        $payload['fulfillment_status'] = $nextStatus;
        if ($carrier !== '') $payload['carrier'] = $carrier;
        if ($trackingNo !== '') $payload['tracking_no'] = $trackingNo;
        $payload[$nextStatus . '_at'] = $now;
        $hist = is_array($payload['history'] ?? null) ? $payload['history'] : [];
        $hist[] = [
            'from'        => $cur,
            'to'          => $nextStatus,
            'at'          => $now,
            'operator'    => trim((string)($meta['operator'] ?? 'admin')) ?: 'admin',
            'carrier'     => $carrier,
            'tracking_no' => $trackingNo,
            'note'        => trim((string)($meta['note'] ?? '')),
        ];
        $payload['history'] = $hist;

        Database::execute(
            "UPDATE of_offer_grants SET payload_json = ? WHERE id = ?",
            [json_encode($payload, JSON_UNESCAPED_UNICODE), $grantId]
        );

        // 同步写入通用 shipments 表（如存在）
        if (in_array($nextStatus, ['shipped', 'delivered'], true)) {
            try {
                $t = Database::query("SELECT name FROM sqlite_master WHERE type='table' AND name='shipments' LIMIT 1");
                if ($t) {
                    $orderNo = (string)($g['order_no'] ?? '');
                    $ex = Database::query("SELECT id FROM shipments WHERE order_id = ? LIMIT 1", [$orderNo]);
                    if ($ex) {
                        Database::execute(
                            "UPDATE shipments SET company = ?, tracking_no = ?, status = ?, updated_at = ? WHERE order_id = ?",
                            [$carrier, $trackingNo, $nextStatus, date('Y-m-d H:i:s'), $orderNo]
                        );
                    } else {
                        Database::execute(
                            "INSERT INTO shipments (order_id, company, tracking_no, status, created_at, updated_at) VALUES (?,?,?,?,?,?)",
                            [$orderNo, $carrier, $trackingNo, $nextStatus, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]
                        );
                    }
                }
            } catch (\Throwable $e) {}
        }

        if (class_exists('EventBus')) {
            EventBus::publish('commerce.shipment.updated', [
                'grant_id'    => $grantId,
                'order_no'    => (string)($g['order_no'] ?? ''),
                'email'       => (string)($g['email'] ?? ''),
                'from'        => $cur,
                'status'      => $nextStatus,
                'carrier'     => $carrier,
                'tracking_no' => $trackingNo,
            ], 'core:offer-backbone');
        }

        return [
            'ok'          => true,
            'grant_id'    => $grantId,
            'from'        => $cur,
            'status'      => $nextStatus,
            'carrier'     => $carrier,
            'tracking_no' => $trackingNo,
            'payload'     => $payload,
        ];
    }

    /**
     * 查询实体商品履约发货列表（可按 fulfillment_status 筛选）。
     *
     * @return list<array<string,mixed>>
     */
    function of_physical_shipments_list(string $fulfillmentStatus = '', int $limit = 100): array {
        of_backbone_ensure();
        $rows = Database::query(
            "SELECT * FROM of_offer_grants WHERE entitlement_type = 'physical_good' ORDER BY granted_at DESC LIMIT " . max(1, min(300, $limit))
        );
        $out = [];
        foreach ($rows as $r) {
            $p = json_decode((string)($r['payload_json'] ?? '{}'), true);
            if (!is_array($p)) $p = [];
            $st = (string)($p['fulfillment_status'] ?? 'pending_shipment');
            if ($fulfillmentStatus !== '' && $st !== $fulfillmentStatus) continue;
            $r['payload'] = $p;
            $r['fulfillment_status'] = $st;
            $r['carrier'] = (string)($p['carrier'] ?? '');
            $r['tracking_no'] = (string)($p['tracking_no'] ?? '');
            $r['allowed_next'] = of_physical_shipment_transitions()[$st] ?? [];
            $out[] = $r;
        }
        return $out;
    }

    /** 查询某客户或某订单的所有全品类权益发放记录 */
    function of_offer_grants_list(array $filters = [], int $limit = 100): array {
        of_backbone_ensure();
        $where = [];
        $params = [];
        if (!empty($filters['email'])) {
            $where[] = 'email = ?';
            $params[] = strtolower(trim((string)$filters['email']));
        }
        if (!empty($filters['order_no'])) {
            $where[] = 'order_no = ?';
            $params[] = trim((string)$filters['order_no']);
        }
        if (!empty($filters['offer_id'])) {
            $where[] = 'offer_id = ?';
            $params[] = trim((string)$filters['offer_id']);
        }
        if (!empty($filters['status'])) {
            $where[] = 'status = ?';
            $params[] = trim((string)$filters['status']);
        }
        $sql = "SELECT * FROM of_offer_grants" . ($where ? (' WHERE ' . implode(' AND ', $where)) : '') . " ORDER BY granted_at DESC LIMIT " . max(1, min(500, $limit));
        $rows = Database::query($sql, $params);
        foreach ($rows as &$r) {
            $r['payload'] = json_decode((string)($r['payload_json'] ?? '{}'), true) ?: [];
        }
        unset($r);
        return $rows;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Campaign 统一增长战役管理 + 实时单战役漏斗与 P&L 战报
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 创建或更新统一增长战役（绑定 Offer + MFlow 任务 + 落地页 + 分群查询）
     *
     * @param array<string,mixed> $in
     * @return array{ok:bool,campaign?:array<string,mixed>,error?:string}
     */
    function of_campaign_save(array $in): array {
        of_backbone_ensure();
        $title = trim((string)($in['title'] ?? ''));
        $slug = strtolower(trim((string)($in['slug'] ?? '')));
        $slug = preg_replace('/[^a-z0-9_-]/', '-', $slug) ?? '';
        $slug = trim(preg_replace('/-+/', '-', $slug) ?? '', '-');
        if ($title === '' && $slug === '') {
            return ['ok' => false, 'error' => '请提供战役标题或 Slug'];
        }
        if ($slug === '') {
            $slug = 'camp-' . date('Ym') . '-' . substr(hash('sha256', $title), 0, 6);
        }
        if ($title === '') $title = $slug;

        $existing = of_campaign_get($slug) ?? (!empty($in['id']) ? of_campaign_get((string)$in['id']) : null);
        $id = $existing ? (string)$existing['id'] : (trim((string)($in['id'] ?? '')) ?: ('camp_' . substr(hash('sha256', $slug), 0, 10)));

        $normList = static function ($val, array $fallback): array {
            if ($val === null) return $fallback;
            if (is_string($val)) $val = preg_split('/[\s,]+/', trim($val)) ?: [];
            return array_values(array_unique(array_filter(array_map('trim', (array)$val))));
        };

        $offerIds = $normList($in['offer_ids'] ?? null, $existing['offer_ids'] ?? []);
        $mflowIds = $normList($in['mflow_task_ids'] ?? null, $existing['mflow_task_ids'] ?? []);
        $pageIds = $normList($in['landing_page_ids'] ?? null, $existing['landing_page_ids'] ?? []);
        $status = in_array((string)($in['status'] ?? ($existing['status'] ?? 'active')), ['draft', 'active', 'paused', 'completed'], true)
            ? (string)($in['status'] ?? ($existing['status'] ?? 'active'))
            : 'active';
        $utm = trim((string)($in['utm_campaign'] ?? ($existing['utm_campaign'] ?? $slug))) ?: $slug;
        $now = date('c');
        $createdAt = $existing ? (string)$existing['created_at'] : $now;

        Database::execute(
            "INSERT OR REPLACE INTO of_campaigns
             (id, slug, title, goal_text, status, offer_ids_json, mflow_task_ids_json, landing_page_ids_json, segment_query, utm_campaign, target_revenue, target_orders, start_date, end_date, owner, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $id, $slug, $title,
                trim((string)($in['goal_text'] ?? ($existing['goal_text'] ?? ''))),
                $status,
                json_encode($offerIds, JSON_UNESCAPED_UNICODE),
                json_encode($mflowIds, JSON_UNESCAPED_UNICODE),
                json_encode($pageIds, JSON_UNESCAPED_UNICODE),
                trim((string)($in['segment_query'] ?? ($existing['segment_query'] ?? ''))),
                $utm,
                max(0.0, round((float)($in['target_revenue'] ?? ($existing['target_revenue'] ?? 0)), 2)),
                max(0, (int)($in['target_orders'] ?? ($existing['target_orders'] ?? 0))),
                trim((string)($in['start_date'] ?? ($existing['start_date'] ?? date('Y-m-d')))),
                trim((string)($in['end_date'] ?? ($existing['end_date'] ?? ''))),
                trim((string)($in['owner'] ?? ($existing['owner'] ?? 'admin'))),
                $createdAt, $now,
            ]
        );
        return ['ok' => true, 'campaign' => of_campaign_get($id) ?? []];
    }

    /** @return array<string,mixed>|null */
    function of_campaign_get(string $idOrSlug): ?array {
        of_backbone_ensure();
        $k = trim($idOrSlug);
        if ($k === '') return null;
        $rows = Database::query("SELECT * FROM of_campaigns WHERE id = ? OR slug = ? LIMIT 1", [$k, $k]);
        return $rows ? of_campaign_hydrate($rows[0]) : null;
    }

    /** @return list<array<string,mixed>> */
    function of_campaign_list(array $filters = [], int $limit = 100): array {
        of_backbone_ensure();
        $where = [];
        $params = [];
        if (!empty($filters['status'])) {
            $where[] = 'status = ?';
            $params[] = (string)$filters['status'];
        }
        $sql = "SELECT * FROM of_campaigns" . ($where ? (' WHERE ' . implode(' AND ', $where)) : '') . " ORDER BY updated_at DESC LIMIT " . max(1, min(500, $limit));
        return array_map('of_campaign_hydrate', Database::query($sql, $params));
    }

    /** 将 Offer / MFlow 任务 / 落地页绑定到指定战役（幂等） */
    function of_campaign_bind(string $campaignId, string $kind, string $refId): array {
        $camp = of_campaign_get($campaignId);
        if (!$camp) return ['ok' => false, 'error' => 'campaign_not_found'];
        $refId = trim($refId);
        if ($refId === '') return ['ok' => false, 'error' => 'missing_ref_id'];
        $field = match ($kind) {
            'offer'        => 'offer_ids',
            'mflow_task'   => 'mflow_task_ids',
            'landing_page' => 'landing_page_ids',
            default        => '',
        };
        if ($field === '') return ['ok' => false, 'error' => 'unsupported_bind_kind'];
        $list = $camp[$field];
        if (!in_array($refId, $list, true)) $list[] = $refId;
        return of_campaign_save(['id' => $camp['id'], 'slug' => $camp['slug'], 'title' => $camp['title'], $field => $list]);
    }

    /**
     * 单战役实时漏斗与 P&L 战报（内容 → 落地页 → 圈人 → 订单 → 净收入 → 裂变佣金 → 目标达成率）
     *
     * @return array<string,mixed>
     */
    function of_campaign_scoreboard(string $campaignId): array {
        of_backbone_ensure();
        $camp = of_campaign_get($campaignId);
        if (!$camp) return ['ok' => false, 'error' => 'campaign_not_found'];

        // 收集关联 Offer（含 slug 列表，兼容按 campaign_id 或 offer_id/product_slug 归因）
        $offers = [];
        $offerIds = [];
        $offerSlugs = [];
        foreach ($camp['offer_ids'] as $oid) {
            $o = of_offer_get($oid);
            if ($o) {
                $offers[] = $o;
                $offerIds[] = $o['id'];
                $offerSlugs[] = $o['slug'];
            }
        }

        // 查询归属本战役的订单
        $orders = [];
        if (Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pf_orders' LIMIT 1")) {
            $allOrders = Database::query("SELECT * FROM pf_orders ORDER BY created_at DESC LIMIT 1000");
            foreach ($allOrders as $o) {
                $cMatch = ((string)($o['campaign_id'] ?? '') === $camp['id']);
                $oMatch = $offerIds && in_array((string)($o['offer_id'] ?? ''), $offerIds, true);
                $sMatch = !$cMatch && !$oMatch && $offerSlugs && in_array((string)($o['product_slug'] ?? ''), $offerSlugs, true);
                if ($cMatch || $oMatch || $sMatch) {
                    $orders[] = $o;
                }
            }
        }

        $paidCount = 0;
        $refundedCount = 0;
        $gross = 0.0;
        $refundedAmt = 0.0;
        $partnerOrders = 0;
        $orderNos = [];
        foreach ($orders as $o) {
            $st = (string)($o['status'] ?? '');
            $amt = (float)($o['amount'] ?? 0);
            $orderNos[] = (string)$o['order_no'];
            if ($st === 'paid') {
                $paidCount++;
                $gross += $amt;
                if (!empty($o['ref_code'])) $partnerOrders++;
            } elseif ($st === 'refunded') {
                $refundedCount++;
                $gross += $amt;
                $refundedAmt += $amt;
            }
        }
        $net = round($gross - $refundedAmt, 2);
        $gross = round($gross, 2);
        $refundedAmt = round($refundedAmt, 2);

        // 统计本战役触发的推广佣金
        $commTotal = 0.0;
        if ($orderNos && Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pf_commissions' LIMIT 1")) {
            $ph = implode(',', array_fill(0, count($orderNos), '?'));
            $cRows = Database::query("SELECT SUM(commission_amount) AS s FROM pf_commissions WHERE order_no IN ({$ph}) AND status != 'clawed_back'", $orderNos);
            $commTotal = round((float)($cRows[0]['s'] ?? 0), 2);
        }

        // 统计权益发放总数
        $grantsActive = 0;
        if ($orderNos) {
            $ph = implode(',', array_fill(0, count($orderNos), '?'));
            $gRows = Database::query("SELECT COUNT(*) AS c FROM of_offer_grants WHERE order_no IN ({$ph}) AND status = 'active'", $orderNos);
            $grantsActive = (int)($gRows[0]['c'] ?? 0);
        }

        // 估算圈人规模（若填写了自然语言分群）
        $audienceMatched = 0;
        if ($camp['segment_query'] !== '' && is_file(__DIR__ . '/UserLoopNlSegment.php')) {
            try {
                require_once __DIR__ . '/UserLoopNlSegment.php';
                $nl = ul_nl_eval_segment(ul_nl_parse_segment($camp['segment_query']));
                $audienceMatched = (int)($nl['matched_count'] ?? 0);
            } catch (\Throwable $e) {}
        }

        $targetRev = (float)$camp['target_revenue'];
        $progressPct = $targetRev > 0 ? round(min(999.0, $net / $targetRev * 100.0), 1) : 0.0;
        $convRate = $audienceMatched > 0 ? round($paidCount / $audienceMatched * 100.0, 2) : 0.0;

        $diagnosis = [];
        if (!$offers) $diagnosis[] = '尚未绑定 Offer 商品权益包，无法形成收款与自动履约闭环';
        if (!$camp['mflow_task_ids']) $diagnosis[] = '尚未绑定 MFlow 内容选题，建议补充获客内容与多渠道分发';
        if ($paidCount === 0 && $offers) $diagnosis[] = '已有商品权益包但尚未产生付费成交，建议检查落地页转化与人群触达';
        if ($paidCount > 0 && $partnerOrders === 0) $diagnosis[] = '已有首批付费买家，建议通过增长飞轮将高满意客户转为 /partner 推广伙伴';
        if (!$diagnosis) $diagnosis[] = '战役全链路运转健康，持续追踪净收入与复购裂变';

        return [
            'ok'       => true,
            'campaign' => $camp,
            'offers'   => $offers,
            'funnel'   => [
                'mflow_tasks'       => count($camp['mflow_task_ids']),
                'landing_pages'     => count($camp['landing_page_ids']),
                'audience_matched'  => $audienceMatched,
                'total_orders'      => count($orders),
                'paid_orders'       => $paidCount,
                'refunded_orders'   => $refundedCount,
                'partner_orders'    => $partnerOrders,
                'active_grants'     => $grantsActive,
                'conversion_rate'   => $convRate,
            ],
            'finance'  => [
                'gross_revenue'     => $gross,
                'refunded_amount'   => $refundedAmt,
                'net_revenue'       => $net,
                'partner_commission'=> $commTotal,
                'net_after_comm'    => round($net - $commTotal, 2),
                'target_revenue'    => $targetRev,
                'progress_pct'      => $progressPct,
            ],
            'diagnosis' => $diagnosis,
        ];
    }
}
