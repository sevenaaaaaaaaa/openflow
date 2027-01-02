<?php
declare(strict_types=1);
/**
 * PayFlowCommerce —— 芭乐 Pay PayFlow 原生商业收口引擎（Batch 3）
 *
 * 在 OpenFlow SQLite 上原生实现完整商业闭环（收编 ledger.json / entitlements.json 影子文件）：
 *   1. 四种收款通道（manual 人工确认 / alipay_rsa2 支付宝 RSA2 / wechat_v3 微信 APIv3 / crypto 加密货币）
 *   2. 一次性付款 + 订阅到期自动续费单 + 扣款失败 1/3/5 天阶梯重试 + 宽限期自动降级
 *   3. 优惠券（百分比/立减）与一次性兑换券（100% 核销）
 *   4. 推荐归因 → 佣金冻结（防退款套利）→ 到期自动解冻 → 提现审批 + /partner 伙伴业绩页
 *   5. 虚拟货自动发货（HMAC-SHA256 签名限时下载 / License Key / 电子发票号）
 *   6. 退款自动撤权 + 佣金自动回扣（clawed_back）+ 按 API Key 限流
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Txn.php';

if (!defined('PF_PAYMENT_CHANNELS')) {
    define('PF_PAYMENT_CHANNELS', [
        'manual'      => ['label' => '人工收款确认',   'mode' => 'offline', 'desc' => '收款码/银行转账，后台一键确认入账'],
        'alipay_rsa2' => ['label' => '支付宝 RSA2',    'mode' => 'online',  'desc' => '当面付 / 电脑网站支付（RSA2 验签）'],
        'wechat_v3'   => ['label' => '微信支付 APIv3', 'mode' => 'online',  'desc' => 'Native / JSAPI / H5（AEAD_AES_256_GCM 回调）'],
        'crypto'      => ['label' => '加密货币 USDT',  'mode' => 'online',  'desc' => 'TRC20 / ERC20 链上交易哈希核验'],
    ]);
}

if (!defined('PF_RETRY_SCHEDULE_DAYS')) {
    define('PF_RETRY_SCHEDULE_DAYS', [1 => 1, 2 => 3, 3 => 5]);
}

if (!function_exists('pf_commerce_ensure')) {

    /**
     * 确保 PayFlow 原生核心表存在（按 PDO 实例缓存）
     */
    function pf_commerce_ensure(): void {
        static $readyConnId = 0;
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec('CREATE TABLE IF NOT EXISTS pf_order_receipts (
            event_key TEXT PRIMARY KEY, fingerprint TEXT NOT NULL
        )');
        $conn->exec("CREATE TABLE IF NOT EXISTS pf_gateway_ops (
            order_no TEXT NOT NULL, kind TEXT NOT NULL, merchant TEXT NOT NULL,
            state TEXT NOT NULL, remote_id TEXT NOT NULL DEFAULT '', reason TEXT NOT NULL DEFAULT '',
            checked_at INTEGER NOT NULL DEFAULT 0, PRIMARY KEY(order_no, kind)
        )");
        $conn->exec("CREATE UNIQUE INDEX IF NOT EXISTS pf_gateway_remote ON pf_gateway_ops(merchant, kind, remote_id) WHERE remote_id <> ''");
        // 渠道部分退款：一笔订单可以有多条退款请求（pf_gateway_ops 每单每类只能一条）
        $conn->exec("CREATE TABLE IF NOT EXISTS pf_gateway_refunds (
            id         TEXT PRIMARY KEY,
            order_no   TEXT NOT NULL,
            merchant   TEXT NOT NULL DEFAULT '',
            amount     REAL NOT NULL DEFAULT 0,
            state      TEXT NOT NULL DEFAULT 'processing',
            remote_id  TEXT NOT NULL DEFAULT '',
            reason     TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT '',
            updated_at TEXT NOT NULL DEFAULT '',
            checked_at INTEGER NOT NULL DEFAULT 0
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_pf_gwrefund_order ON pf_gateway_refunds(order_no, state)");
        $conn->exec("CREATE TABLE IF NOT EXISTS pf_mandates (
            subscription_id TEXT PRIMARY KEY, external_no TEXT UNIQUE NOT NULL, merchant TEXT NOT NULL,
            scene TEXT NOT NULL, terms TEXT NOT NULL, state TEXT NOT NULL, agreement_no TEXT UNIQUE
        )");
        $conn->exec("CREATE TABLE IF NOT EXISTS pf_orders (
            order_no              TEXT PRIMARY KEY,
            email                 TEXT NOT NULL DEFAULT '',
            product_slug          TEXT NOT NULL DEFAULT '',
            offer_id              TEXT NOT NULL DEFAULT '',
            campaign_id           TEXT NOT NULL DEFAULT '',
            amount                REAL NOT NULL DEFAULT 0,
            original_amount       REAL NOT NULL DEFAULT 0,
            discount_amount       REAL NOT NULL DEFAULT 0,
            currency              TEXT NOT NULL DEFAULT 'CNY',
            channel               TEXT NOT NULL DEFAULT 'manual',
            coupon_code           TEXT NOT NULL DEFAULT '',
            ref_code              TEXT NOT NULL DEFAULT '',
            status                TEXT NOT NULL DEFAULT 'pending',
            delivery_type         TEXT NOT NULL DEFAULT 'license',
            idempotency_key       TEXT NOT NULL DEFAULT '',
            invoice_no            TEXT NOT NULL DEFAULT '',
            paid_at               TEXT NOT NULL DEFAULT '',
            refunded_at           TEXT NOT NULL DEFAULT '',
            created_at            TEXT NOT NULL DEFAULT '',
            updated_at            TEXT NOT NULL DEFAULT ''
        )");
        pf_ensure_table_columns($conn, 'pf_orders', [
            'offer_id'       => "TEXT NOT NULL DEFAULT ''",
            'campaign_id'    => "TEXT NOT NULL DEFAULT ''",
            'refund_amount'  => "REAL NOT NULL DEFAULT 0",
            'refund_reason'  => "TEXT NOT NULL DEFAULT ''",
            'refund_ref'     => "TEXT NOT NULL DEFAULT ''",
            'chargeback_at'  => "TEXT NOT NULL DEFAULT ''",
            'dispute_reason' => "TEXT NOT NULL DEFAULT ''",
            'dispute_ref'    => "TEXT NOT NULL DEFAULT ''",
        ]);
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_pf_orders_email ON pf_orders(email, status)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_pf_orders_ref ON pf_orders(ref_code, status)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_pf_orders_camp ON pf_orders(campaign_id, status)");

        $conn->exec("CREATE TABLE IF NOT EXISTS pf_entitlements (
            email      TEXT PRIMARY KEY,
            active     INTEGER NOT NULL DEFAULT 0,
            level      TEXT NOT NULL DEFAULT 'free',
            product    TEXT NOT NULL DEFAULT '',
            order_no   TEXT NOT NULL DEFAULT '',
            last_event TEXT NOT NULL DEFAULT '',
            expires_at TEXT NOT NULL DEFAULT '',
            updated_at TEXT NOT NULL DEFAULT ''
        )");
        // 订单级权益：旧表按邮箱只有一行（永远是最新订单），客户买多单时
        // 退旧单撤不掉权益、退最新单又会把全部权益一起撤掉。这里按订单记，
        // 旧表那一行降级为「邮箱级汇总」，所有旧读者继续可用。
        $conn->exec("CREATE TABLE IF NOT EXISTS pf_order_entitlements (
            email      TEXT NOT NULL,
            order_no   TEXT NOT NULL,
            active     INTEGER NOT NULL DEFAULT 0,
            level      TEXT NOT NULL DEFAULT 'free',
            product    TEXT NOT NULL DEFAULT '',
            last_event TEXT NOT NULL DEFAULT '',
            expires_at TEXT NOT NULL DEFAULT '',
            updated_at TEXT NOT NULL DEFAULT '',
            PRIMARY KEY (email, order_no)
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_pf_order_ent_email ON pf_order_entitlements(email, active)");
        // 迁移：把旧表里带订单号的行回填成订单级记录（幂等，只补不覆盖）
        try {
            $conn->exec("INSERT OR IGNORE INTO pf_order_entitlements (email, order_no, active, level, product, last_event, expires_at, updated_at)
                SELECT email, order_no, active, level, product, last_event, expires_at, updated_at FROM pf_entitlements WHERE order_no <> ''");
        } catch (\Throwable $e) {}

        $conn->exec("CREATE TABLE IF NOT EXISTS pf_subscriptions (
            id                 TEXT PRIMARY KEY,
            email              TEXT NOT NULL,
            product_slug       TEXT NOT NULL,
            plan_days          INTEGER NOT NULL DEFAULT 30,
            amount             REAL NOT NULL DEFAULT 0,
            channel            TEXT NOT NULL DEFAULT 'manual',
            status             TEXT NOT NULL DEFAULT 'active',
            current_period_end TEXT NOT NULL DEFAULT '',
            retry_count        INTEGER NOT NULL DEFAULT 0,
            next_retry_at      TEXT NOT NULL DEFAULT '',
            grace_until        TEXT NOT NULL DEFAULT '',
            member_id          TEXT NOT NULL DEFAULT '',
            plan_id            TEXT NOT NULL DEFAULT '',
            auto_renew         INTEGER NOT NULL DEFAULT 1,
            cancel_at          TEXT NOT NULL DEFAULT '',
            cancel_reason      TEXT NOT NULL DEFAULT '',
            last_reminder      TEXT NOT NULL DEFAULT '',
            source             TEXT NOT NULL DEFAULT 'payflow',
            created_at         TEXT NOT NULL DEFAULT '',
            updated_at         TEXT NOT NULL DEFAULT ''
        )");
        pf_ensure_table_columns($conn, 'pf_subscriptions', [
            'member_id'     => "TEXT NOT NULL DEFAULT ''",
            'plan_id'       => "TEXT NOT NULL DEFAULT ''",
            'auto_renew'    => "INTEGER NOT NULL DEFAULT 1",
            'cancel_at'     => "TEXT NOT NULL DEFAULT ''",
            'cancel_reason' => "TEXT NOT NULL DEFAULT ''",
            'last_reminder' => "TEXT NOT NULL DEFAULT ''",
            'source'        => "TEXT NOT NULL DEFAULT 'payflow'",
        ]);
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_pf_subs_status ON pf_subscriptions(status, current_period_end)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_pf_subs_member ON pf_subscriptions(member_id, status)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_pf_subs_email ON pf_subscriptions(email, status)");

        $conn->exec("CREATE TABLE IF NOT EXISTS pf_coupons (
            code       TEXT PRIMARY KEY,
            kind       TEXT NOT NULL DEFAULT 'percent',
            value      REAL NOT NULL DEFAULT 0,
            max_uses   INTEGER NOT NULL DEFAULT 0,
            used_count INTEGER NOT NULL DEFAULT 0,
            expires_at TEXT NOT NULL DEFAULT '',
            enabled    INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT ''
        )");

        $conn->exec("CREATE TABLE IF NOT EXISTS pf_commissions (
            id                TEXT PRIMARY KEY,
            partner_code      TEXT NOT NULL,
            partner_email     TEXT NOT NULL DEFAULT '',
            order_no          TEXT NOT NULL UNIQUE,
            buyer_email       TEXT NOT NULL DEFAULT '',
            order_amount      REAL NOT NULL DEFAULT 0,
            rate              REAL NOT NULL DEFAULT 0.2,
            commission_amount REAL NOT NULL DEFAULT 0,
            status            TEXT NOT NULL DEFAULT 'frozen',
            freeze_until      TEXT NOT NULL DEFAULT '',
            created_at        TEXT NOT NULL DEFAULT '',
            updated_at        TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_pf_comm_partner ON pf_commissions(partner_code, status)");

        $conn->exec("CREATE TABLE IF NOT EXISTS pf_withdrawals (
            id             TEXT PRIMARY KEY,
            partner_code   TEXT NOT NULL,
            partner_email  TEXT NOT NULL DEFAULT '',
            amount         REAL NOT NULL DEFAULT 0,
            payout_account TEXT NOT NULL DEFAULT '',
            status         TEXT NOT NULL DEFAULT 'pending',
            operator       TEXT NOT NULL DEFAULT '',
            note           TEXT NOT NULL DEFAULT '',
            created_at     TEXT NOT NULL DEFAULT '',
            updated_at     TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_pf_wd_partner ON pf_withdrawals(partner_code, status)");

        $conn->exec("CREATE TABLE IF NOT EXISTS pf_deliveries (
            id           TEXT PRIMARY KEY,
            order_no     TEXT NOT NULL UNIQUE,
            email        TEXT NOT NULL DEFAULT '',
            product_slug TEXT NOT NULL DEFAULT '',
            kind         TEXT NOT NULL DEFAULT 'license',
            license_key  TEXT NOT NULL DEFAULT '',
            download_url TEXT NOT NULL DEFAULT '',
            invoice_no   TEXT NOT NULL DEFAULT '',
            expires_at   TEXT NOT NULL DEFAULT '',
            created_at   TEXT NOT NULL DEFAULT ''
        )");

        $conn->exec("CREATE TABLE IF NOT EXISTS pf_rate_hits (
            id      INTEGER PRIMARY KEY AUTOINCREMENT,
            api_key TEXT NOT NULL,
            hit_ts  INTEGER NOT NULL
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_pf_rate_key_ts ON pf_rate_hits(api_key, hit_ts)");

        $conn->exec("CREATE TABLE IF NOT EXISTS pf_exception_cases (
            id          TEXT PRIMARY KEY,
            order_no    TEXT NOT NULL,
            kind        TEXT NOT NULL,
            severity    TEXT NOT NULL DEFAULT 'medium',
            status      TEXT NOT NULL DEFAULT 'open',
            summary     TEXT NOT NULL DEFAULT '',
            remote_id   TEXT NOT NULL DEFAULT '',
            assignee    TEXT NOT NULL DEFAULT '',
            resolution  TEXT NOT NULL DEFAULT '',
            resolved_by TEXT NOT NULL DEFAULT '',
            resolved_at TEXT NOT NULL DEFAULT '',
            created_at  TEXT NOT NULL DEFAULT '',
            updated_at  TEXT NOT NULL DEFAULT '',
            UNIQUE(order_no, kind)
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_pf_exc_status ON pf_exception_cases(status, severity, updated_at)");

        $conn->exec("CREATE TABLE IF NOT EXISTS pf_exception_logs (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            case_id    TEXT NOT NULL,
            order_no   TEXT NOT NULL,
            action     TEXT NOT NULL,
            operator   TEXT NOT NULL DEFAULT 'system',
            note       TEXT NOT NULL DEFAULT '',
            meta_json  TEXT NOT NULL DEFAULT '{}',
            created_at TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_pf_exc_logs_case ON pf_exception_logs(case_id, id)");

        $readyConnId = $cid;
    }

    /**
     * 幂等补齐历史 SQLite 表的新增列（兼容旧库无损平滑升级）
     *
     * @param array<string,string> $columns
     */
    function pf_ensure_table_columns(\PDO $conn, string $table, array $columns): void {
        $existing = [];
        $st = $conn->query("PRAGMA table_info({$table})");
        if ($st) {
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $col) {
                $existing[(string)($col['name'] ?? '')] = true;
            }
        }
        foreach ($columns as $name => $ddl) {
            if (!isset($existing[$name])) {
                $conn->exec("ALTER TABLE {$table} ADD COLUMN {$name} {$ddl}");
            }
        }
    }

    function pf_signing_secret(): string {
        if (function_exists('json_read') && defined('DATA_DIR')) {
            $s = (string)(json_read(DATA_DIR . '/settings.json')['install_secret'] ?? '');
            if ($s !== '') return $s;
        }
        return 'openflow_payflow_secret';
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 一、优惠券与一次性兑换券
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    function pf_coupon_save(array $in): array {
        pf_commerce_ensure();
        $code = strtoupper(trim((string)($in['code'] ?? '')));
        if ($code === '') return ['ok' => false, 'error' => '缺少优惠券码 code'];
        $kind = in_array((string)($in['kind'] ?? 'percent'), ['percent', 'fixed', 'redeem'], true)
            ? (string)($in['kind'] ?? 'percent')
            : 'percent';
        $val = max(0.0, (float)($in['value'] ?? ($kind === 'redeem' ? 100.0 : 10.0)));
        $maxUses = max(0, (int)($in['max_uses'] ?? ($kind === 'redeem' ? 1 : 0)));
        $expiresAt = trim((string)($in['expires_at'] ?? ''));
        $enabled = array_key_exists('enabled', $in) ? (!empty($in['enabled']) ? 1 : 0) : 1;

        Database::execute(
            "INSERT OR REPLACE INTO pf_coupons (code, kind, value, max_uses, used_count, expires_at, enabled, created_at)
             VALUES (?,?,?,?,COALESCE((SELECT used_count FROM pf_coupons WHERE code = ?), 0),?,?,?)",
            [$code, $kind, $val, $maxUses, $code, $expiresAt, $enabled, date('c')]
        );
        $rows = Database::query("SELECT * FROM pf_coupons WHERE code = ? LIMIT 1", [$code]);
        return ['ok' => true, 'coupon' => $rows[0] ?? []];
    }

    /**
     * 校验并计算优惠券/兑换券折后金额（不消耗次数，下单时再递增 used_count）
     *
     * @return array{ok:bool,discount:float,final_amount:float,kind?:string,error?:string}
     */
    function pf_coupon_apply(string $code, float $amount, ?int $nowTs = null): array {
        pf_commerce_ensure();
        $code = strtoupper(trim($code));
        $amount = max(0.0, round($amount, 2));
        if ($code === '') return ['ok' => true, 'discount' => 0.0, 'final_amount' => $amount];

        $rows = Database::query("SELECT * FROM pf_coupons WHERE code = ? LIMIT 1", [$code]);
        if (!$rows) return ['ok' => false, 'discount' => 0.0, 'final_amount' => $amount, 'error' => 'coupon_not_found'];
        $c = $rows[0];
        if (empty($c['enabled'])) return ['ok' => false, 'discount' => 0.0, 'final_amount' => $amount, 'error' => 'coupon_disabled'];
        $now = $nowTs ?? time();
        if (!empty($c['expires_at']) && strtotime((string)$c['expires_at']) && strtotime((string)$c['expires_at']) < $now) {
            return ['ok' => false, 'discount' => 0.0, 'final_amount' => $amount, 'error' => 'coupon_expired'];
        }
        $max = (int)$c['max_uses'];
        if ($max > 0 && (int)$c['used_count'] >= $max) {
            return ['ok' => false, 'discount' => 0.0, 'final_amount' => $amount, 'error' => 'coupon_exhausted'];
        }

        $kind = (string)$c['kind'];
        $val = (float)$c['value'];
        $discount = 0.0;
        if ($kind === 'redeem') $discount = $amount;
        elseif ($kind === 'percent') $discount = round($amount * min(100.0, $val) / 100.0, 2);
        elseif ($kind === 'fixed') $discount = min($amount, round($val, 2));

        return [
            'ok'           => true,
            'kind'         => $kind,
            'discount'     => $discount,
            'final_amount' => max(0.0, round($amount - $discount, 2)),
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 二、四通道收款订单 + 虚拟货自动发货 + 权益/退款闭环
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 创建一笔收款订单（支持四通道 + 优惠券/兑换券 + 推荐归因 ref_code；若兑换券 0 元直接自动成交）
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    function pf_order_create(array $in): array {
        pf_commerce_ensure();
        $email = strtolower(trim((string)($in['email'] ?? '')));
        $product = trim((string)($in['product_slug'] ?? $in['product'] ?? ''));
        $origAmount = max(0.0, round((float)($in['amount'] ?? 0), 2));
        if ($email === '' || $product === '') {
            return ['ok' => false, 'error' => '需要提供 email 与 product_slug'];
        }

        $channel = strtolower(trim((string)($in['channel'] ?? 'manual')));
        if (!isset(PF_PAYMENT_CHANNELS[$channel]) && $channel !== 'stripe') $channel = 'manual';
        $couponCode = strtoupper(trim((string)($in['coupon_code'] ?? '')));
        $discount = 0.0;
        $finalAmount = $origAmount;

        if ($couponCode !== '') {
            $app = pf_coupon_apply($couponCode, $origAmount);
            if (empty($app['ok'])) return $app;
            $discount = $app['discount'];
            $finalAmount = $app['final_amount'];
        }

        $orderNo = trim((string)($in['order_no'] ?? '')) ?: ('PF-' . date('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)));
        $offerId = trim((string)($in['offer_id'] ?? ''));
        $campaignId = trim((string)($in['campaign_id'] ?? ''));
        $refCode = trim((string)($in['ref_code'] ?? ''));
        $currency = strtoupper(trim((string)($in['currency'] ?? 'CNY'))) ?: 'CNY';
        $deliveryType = trim((string)($in['delivery_type'] ?? 'license')) ?: 'license';
        $now = date('c');

        // V5 工作空间独立配额：新建订单占用 orders 配额
        $ofWsId = function_exists('workspace_current_id') ? workspace_current_id() : '';
        $ofQuotaConsumed = false;
        if ($ofWsId !== '' && function_exists('workspace_quota_consume')) {
            $ofQ = workspace_quota_consume(null, 'orders', 1);
            if (empty($ofQ['ok'])) {
                return ['ok' => false, 'error' => 'quota_exceeded', 'resource' => 'orders', 'quota' => $ofQ];
            }
            $ofQuotaConsumed = true;
        }
        try {
            Database::execute(
                "INSERT INTO pf_orders
                 (order_no, email, product_slug, offer_id, campaign_id, amount, original_amount, discount_amount, currency, channel, coupon_code, ref_code, status, delivery_type, idempotency_key, invoice_no, paid_at, refunded_at, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
                [$orderNo, $email, $product, $offerId, $campaignId, $finalAmount, $origAmount, $discount, $currency, $channel, $couponCode, $refCode, 'pending', $deliveryType, 'ord:' . $orderNo, '', '', '', $now, $now]
            );
            if ($couponCode !== '') {
                Database::execute("UPDATE pf_coupons SET used_count = used_count + 1 WHERE code = ?", [$couponCode]);
            }
        } catch (\Throwable $e) {
            if ($ofQuotaConsumed && function_exists('workspace_quota_release')) {
                workspace_quota_release(null, 'orders', 1);
            }
            throw $e;
        }

        // 0 元兑换券订单直接走自动入账与发货闭环
        if ($finalAmount <= 0.0 && $couponCode !== '') {
            return pf_order_mark_paid($orderNo, $in);
        }

        $rows = Database::query("SELECT * FROM pf_orders WHERE order_no = ? LIMIT 1", [$orderNo]);
        return ['ok' => true, 'order' => $rows[0] ?? []];
    }

    /**
     * 虚拟货自动发货（幂等生成 License Key + HMAC 签名限时下载 URL + 电子发票号）
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    function pf_auto_deliver(array $order, array $opts = []): array {
        pf_commerce_ensure();
        $orderNo = (string)($order['order_no'] ?? '');
        if ($orderNo === '') return ['ok' => false, 'error' => 'missing_order_no'];

        $existing = Database::query("SELECT * FROM pf_deliveries WHERE order_no = ? LIMIT 1", [$orderNo]);
        if ($existing) return ['ok' => true, 'deduped' => true, 'delivery' => $existing[0]];

        $email = (string)($order['email'] ?? '');
        $product = (string)($order['product_slug'] ?? '');
        $kind = (string)($order['delivery_type'] ?? 'license');
        $hash = strtoupper(hash('sha256', $orderNo . '|' . $email . '|' . pf_signing_secret()));
        $licenseKey = 'OF-LIC-' . substr($hash, 0, 4) . '-' . substr($hash, 4, 4) . '-' . substr($hash, 8, 4);
        $invoiceNo = $order['invoice_no'] ?: 'INV-' . date('Ymd') . '-' . substr($hash, 12, 6);

        $ttl = max(300, (int)($opts['download_ttl'] ?? 86400));
        $expTs = time() + $ttl;
        $dlPath = trim((string)($opts['download_path'] ?? ('/downloads/' . $product . '.zip')));
        $sig = hash_hmac('sha256', $dlPath . '|' . $orderNo . '|' . $expTs, pf_signing_secret());
        $downloadUrl = $dlPath . '?order=' . urlencode($orderNo) . '&exp=' . $expTs . '&sig=' . $sig;
        $now = date('c');
        $id = 'del_' . substr(hash('sha256', $orderNo), 0, 12);

        Database::execute(
            "INSERT OR IGNORE INTO pf_deliveries (id, order_no, email, product_slug, kind, license_key, download_url, invoice_no, expires_at, created_at)
             VALUES (?,?,?,?,?,?,?,?,?,?)",
            [$id, $orderNo, $email, $product, $kind, $licenseKey, $downloadUrl, $invoiceNo, gmdate('Y-m-d\TH:i:s\Z', $expTs), $now]
        );
        Database::execute("UPDATE pf_orders SET invoice_no = ? WHERE order_no = ?", [$invoiceNo, $orderNo]);

        $saved = Database::query("SELECT * FROM pf_deliveries WHERE order_no = ? LIMIT 1", [$orderNo]);
        return ['ok' => true, 'deduped' => false, 'delivery' => $saved[0] ?? []];
    }

    /**
     * 核验虚拟货 License Key 是否有效且未退款
     *
     * @return array<string,mixed>
     */
    function pf_verify_license(string $licenseKey): array {
        pf_commerce_ensure();
        $rows = Database::query(
            "SELECT d.*, o.status AS order_status FROM pf_deliveries d LEFT JOIN pf_orders o ON d.order_no = o.order_no WHERE d.license_key = ? LIMIT 1",
            [strtoupper(trim($licenseKey))]
        );
        if (!$rows) return ['valid' => false, 'error' => 'license_not_found'];
        $r = $rows[0];
        $valid = ($r['order_status'] ?? 'paid') === 'paid';
        return [
            'valid'        => $valid,
            'order_no'     => (string)$r['order_no'],
            'email'        => (string)$r['email'],
            'product_slug' => (string)$r['product_slug'],
            'order_status' => (string)($r['order_status'] ?? ''),
            'invoice_no'   => (string)$r['invoice_no'],
        ];
    }

    /**
     * 写入/更新 SQLite 权益表
     *
     * @param array<string,mixed> $ent
     */
    function pf_entitlement_put(array $ent): void {
        pf_commerce_ensure();
        $email = strtolower(trim((string)($ent['email'] ?? '')));
        if ($email === '') return;
        $orderNo = trim((string)($ent['order_no'] ?? ''));
        if ($orderNo !== '') { pf_order_entitlement_put($ent); return; }
        // 没有订单号：保持旧行为，直接写邮箱级（兼容老调用方）
        Database::execute(
            "INSERT OR REPLACE INTO pf_entitlements (email, active, level, product, order_no, last_event, expires_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?)",
            [
                $email,
                !empty($ent['active']) ? 1 : 0,
                (string)($ent['level'] ?? 'free'),
                (string)($ent['product'] ?? ''),
                '',
                (string)($ent['last_event'] ?? ''),
                (string)($ent['expires_at'] ?? ''),
                (string)($ent['updated_at'] ?? date('c')),
            ]
        );
    }

    /** 等级权重：free < pro < 其它付费等级（未知等级按更高处理，避免汇总时误降级） */
    function pf_entitlement_level_rank(string $level): int {
        $lv = strtolower(trim($level));
        if ($lv === '' || $lv === 'free') return 0;
        if ($lv === 'pro') return 10;
        return 20;
    }

    /** 写一条订单级权益，并刷新邮箱级汇总 */
    function pf_order_entitlement_put(array $ent): void {
        pf_commerce_ensure();
        $email = strtolower(trim((string)($ent['email'] ?? '')));
        $orderNo = trim((string)($ent['order_no'] ?? ''));
        if ($email === '' || $orderNo === '') return;
        Database::execute(
            "INSERT OR REPLACE INTO pf_order_entitlements (email, order_no, active, level, product, last_event, expires_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?)",
            [
                $email, $orderNo,
                !empty($ent['active']) ? 1 : 0,
                (string)($ent['level'] ?? 'free'),
                (string)($ent['product'] ?? ''),
                (string)($ent['last_event'] ?? ''),
                (string)($ent['expires_at'] ?? ''),
                (string)($ent['updated_at'] ?? date('c')),
            ]
        );
        pf_entitlement_rollup($email);
    }

    /**
     * 邮箱级汇总：按订单级权益重算旧表那一行（旧读者 pf_entitlement_get / list 全部继续可用）。
     * 没有订单级记录时不动旧表（兼容迁移前只有邮箱级权益的数据）。
     */
    function pf_entitlement_rollup(string $email, string $preferOrderNo = ''): void {
        pf_commerce_ensure();
        $email = strtolower(trim($email));
        if ($email === '') return;
        // 先按「最近更新 → 后插入」排好，遍历时只在严格更优时才替换，保证同级同到期时取最新那单
        $rows = Database::query("SELECT * FROM pf_order_entitlements WHERE email = ? ORDER BY updated_at DESC, rowid DESC", [$email]);
        if (!$rows) return;

        $active = array_values(array_filter($rows, static fn($r): bool => !empty($r['active'])));
        if (!$active) {
            // 没有有效权益：旧表要指向「刚被撤销的那一单」，下游（会员镜像降级等）靠 order_no 判定
            $last = $rows[0];
            if ($preferOrderNo !== '') {
                foreach ($rows as $r) {
                    if ((string)$r['order_no'] === $preferOrderNo) { $last = $r; break; }
                }
            }
            Database::execute(
                "INSERT OR REPLACE INTO pf_entitlements (email, active, level, product, order_no, last_event, expires_at, updated_at)
                 VALUES (?,0,'free',?,?,?,'',?)",
                [$email, (string)$last['product'], (string)$last['order_no'], (string)$last['last_event'], (string)$last['updated_at']]
            );
            return;
        }
        // 代表行：等级最高 → 到期最晚 → 其余保持「最近更新」优先（结果稳定可预期）
        $top = null;
        foreach ($active as $r) {
            if ($top === null) { $top = $r; continue; }
            $ra = pf_entitlement_level_rank((string)$r['level']);
            $rb = pf_entitlement_level_rank((string)$top['level']);
            if ($ra > $rb) { $top = $r; continue; }
            if ($ra < $rb) continue;
            if (strcmp((string)($r['expires_at'] ?? ''), (string)($top['expires_at'] ?? '')) > 0) $top = $r;
        }
        Database::execute(
            "INSERT OR REPLACE INTO pf_entitlements (email, active, level, product, order_no, last_event, expires_at, updated_at)
             VALUES (?,1,?,?,?,?,?,?)",
            [$email, (string)$top['level'], (string)$top['product'], (string)$top['order_no'],
             (string)$top['last_event'], (string)$top['expires_at'], (string)$top['updated_at']]
        );
    }

    /**
     * 按订单撤销权益并刷新汇总；这条订单没有订单级记录时回退旧表（兼容迁移前数据）。
     */
    function pf_order_entitlement_revoke(string $email, string $orderNo, string $event, string $now): void {
        pf_commerce_ensure();
        $email = strtolower(trim($email));
        $orderNo = trim($orderNo);
        if ($email === '' || $orderNo === '') return;
        $changed = Database::execute(
            "UPDATE pf_order_entitlements SET active=0, level='free', last_event=?, expires_at='', updated_at=? WHERE email=? AND order_no=?",
            [$event, $now, $email, $orderNo]
        );
        if ($changed) { pf_entitlement_rollup($email, $orderNo); return; }
        Database::execute(
            "UPDATE pf_entitlements SET active=0, level='free', last_event=?, expires_at='', updated_at=? WHERE email=? AND order_no=?",
            [$event, $now, $email, $orderNo]
        );
    }

    /**
     * 按「邮箱 + 商品 + 订单号（或续费单到期日）」撤销权益（订阅取消 / 过期用）。
     */
    function pf_entitlement_revoke_where(string $email, string $product, string $orderNo, string $expiresAt, string $event, string $now): void {
        pf_commerce_ensure();
        $email = strtolower(trim($email));
        if ($email === '') return;
        $changed = Database::execute(
            "UPDATE pf_order_entitlements SET active=0, level='free', last_event=?, expires_at='', updated_at=?
             WHERE email=? AND product=? AND (order_no=? OR (order_no LIKE 'RNW-%' AND expires_at=?))",
            [$event, $now, $email, $product, $orderNo, $expiresAt]
        );
        if ($changed) { pf_entitlement_rollup($email, $orderNo); return; }
        Database::execute(
            "UPDATE pf_entitlements SET active=0, level='free', last_event=?, expires_at='', updated_at=?
             WHERE email=? AND product=? AND (order_no=? OR (order_no LIKE 'RNW-%' AND expires_at=?))",
            [$event, $now, $email, $product, $orderNo, $expiresAt]
        );
    }

    /** @return array<string,mixed> */
    function pf_entitlement_get(string $email): array {
        pf_commerce_ensure();
        $email = strtolower(trim($email));
        $rows = Database::query("SELECT * FROM pf_entitlements WHERE email = ? LIMIT 1", [$email]);
        if (!$rows) return ['email' => $email, 'active' => false, 'level' => 'free'];
        $r = $rows[0];
        $r['active'] = !empty($r['active']);
        return $r;
    }

    /** @return list<array<string,mixed>> */
    function pf_entitlement_list(int $limit = 200): array {
        pf_commerce_ensure();
        $limit = max(1, min(1000, $limit));
        $rows = Database::query("SELECT * FROM pf_entitlements ORDER BY updated_at DESC LIMIT {$limit}");
        foreach ($rows as &$r) $r['active'] = !empty($r['active']);
        unset($r);
        return $rows;
    }

    // PayFlow 决定状态；购物车文件只保留商品明细和供旧读取方使用的投影。
    function pf_project_cart(array $order, string $status, string $now, string $reason = ''): array {
        if (!str_starts_with($order['order_no'], 'cart_')) return [];
        $products = [];
        $result = json_update(DATA_DIR . '/shop/orders.json', static function (array $orders) use ($order, $status, $now, $reason, &$products) {
            foreach ($orders as &$cart) {
                if ($cart['id'] !== $order['order_no']) continue;
                if (($cart['email'] ?? '') !== $order['email'] || ($cart['product_slug'] ?? '') !== $order['product_slug']
                    || (float)$cart['total'] !== (float)$order['amount']) {
                    throw new RuntimeException('购物车与 PayFlow 订单不一致，请核账');
                }
                $products = array_column($cart['items'], 'id');
                $cart['status'] = $status;
                $cart[$status . '_at'] = $now;
                $cart['payment_method'] = $order['channel'];
                if ($status === 'refunded') {
                    $cart['refund_amount'] = $cart['total'];
                    $cart['refund_reason'] = $reason;
                } elseif (!empty($cart['coupon'])) {
                    require_once __DIR__ . '/CouponSystem.php';
                    $coupon = coupon_by_code($cart['coupon']);
                    if ($coupon) coupon_mark_used($coupon['id'], $cart['member_id'], $cart['id']);
                }
                return $orders;
            }
            throw new RuntimeException('购物车订单不存在');
        });
        if (!$result['ok']) throw new RuntimeException('购物车订单更新失败');
        return $products;
    }

    /**
     * 标记订单已支付（幂等）→ 激活权益 + 虚拟货自动发货 + 生成冻结佣金 + 广播 commerce.order.paid（触发 LearnFlow 开课与 UserLoop 实名归因）
     *
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    function pf_order_mark_paid(string $orderNo, array $opts = []): array {
        pf_commerce_ensure();
        return pf_transition_order($orderNo, 'paid', $opts);
    }

    /**
     * 成交反哺 CDP LTV 与「成交真相账本」（data/growth/conversions.json）。
     *
     * 只写数据：给 CDP 客户累加 LTV、写成交信号 props/标签，并把这一单并入账本；
     * 刻意不调用 flow_handle('purchase')，因此不会触发任何自动化流程或对外消息。
     * 幂等与退款回冲都由成交流水（data/growth/txns/<order_no>.json）保证。
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    function pf_growth_record_conversion(array $order, array $opts = []): array {
        $orderNo = trim((string)($order['order_no'] ?? ''));
        if ($orderNo === '') return ['ok' => false, 'error' => 'missing_order_no'];
        if (!function_exists('growth_signal_conversion')) {
            if (!is_file(__DIR__ . '/GrowthSignal.php')) return ['ok' => false, 'error' => 'growth_signal_missing'];
            require_once __DIR__ . '/GrowthSignal.php';
        }
        if (!function_exists('cdp_find') && is_file(__DIR__ . '/CdpSync.php')) {
            require_once __DIR__ . '/CdpSync.php';
        }

        $amount = (float)($order['amount'] ?? 0);
        $source = trim((string)($opts['utm_source'] ?? ''));
        if ($source === '') $source = trim((string)($order['campaign_id'] ?? ''));
        if ($source === '') $source = trim((string)($order['channel'] ?? ''));
        if ($source === '') $source = 'payflow';
        $segment = trim((string)($opts['segment'] ?? ''));

        return growth_signal_conversion([
            'email'     => (string)($order['email'] ?? ''),
            'member_id' => (string)($opts['member_id'] ?? ''),
            'uid'       => (string)($opts['visitor_id'] ?? ''),
            'amount'    => $amount,
            'source'    => $source,
            'segment'   => $segment,
            'label'     => (string)($order['product_slug'] ?? ''),
            'order_id'  => $orderNo,
            'currency'  => (string)($order['currency'] ?? 'CNY'),
        ]);
    }

    /**
     * 退款回冲：按实际退款金额把这一单从 CDP LTV 与成交账本里倒扣（幂等；从未记账则跳过）。
     * 在订单状态已成功转为 refunded 之后调用，失败不影响退款本身。
     *
     * @param array<string,mixed> $order
     * @return array<string,mixed>
     */
    function pf_growth_reverse_conversion(string $orderNo, array $order = [], ?float $amount = null): array {
        $orderNo = trim($orderNo);
        if ($orderNo === '') return ['ok' => false, 'error' => 'missing_order_no'];
        if (!function_exists('growth_signal_reversal')) {
            if (!is_file(__DIR__ . '/GrowthSignal.php')) return ['ok' => false, 'error' => 'growth_signal_missing'];
            require_once __DIR__ . '/GrowthSignal.php';
        }
        if (!$order) {
            try { $order = Database::query('SELECT * FROM pf_orders WHERE order_no = ? LIMIT 1', [$orderNo])[0] ?? []; }
            catch (\Throwable $e) { $order = []; }
        }
        return growth_signal_reversal([
            'order_id'  => $orderNo,
            'amount'    => $amount !== null ? (float)$amount : (float)($order['amount'] ?? 0),
            'currency'  => (string)($order['currency'] ?? 'CNY'),
            'email'     => (string)($order['email'] ?? ''),
            'member_id' => (string)($order['member_id'] ?? ''),
        ]);
    }

    function pf_transition_order(string $orderNo, string $status, array $opts): array {
        return txn_run(static function () use ($orderNo, $status, $opts) {
            $now = date('c');
            $changed = $status === 'paid'
                ? Database::execute("UPDATE pf_orders SET status='paid', paid_at=?, updated_at=? WHERE order_no=? AND status='pending'", [$now, $now, $orderNo])
                : Database::execute("UPDATE pf_orders SET status='refunded', refunded_at=?, updated_at=? WHERE order_no=? AND status='paid'", [$now, $now, $orderNo]);
            $order = Database::query('SELECT * FROM pf_orders WHERE order_no=?', [$orderNo])[0] ?? null;
            if (!$order) return ['ok' => false, 'error' => 'order_not_found'];
            if (!$changed) {
                return $order['status'] === $status ? ['ok' => true, 'deduped' => true, 'order' => $order]
                    : ['ok' => false, 'error' => 'invalid_order_transition'];
            }
            $opts['products'] = pf_project_cart($order, $status, $now, $opts['reason'] ?? '');
            $res = $status === 'paid' ? pf_fulfill_order($order, $opts) : pf_revoke_order($order, $opts['reason']);
            // V5 公测漏斗：工作空间内首笔真实（非 demo）订单支付成功 → first_order
            $ofWsId = function_exists('workspace_current_id') ? workspace_current_id() : '';
            if ($status === 'paid' && !empty($res['ok']) && empty($res['deduped']) && empty($order['is_demo']) && !str_starts_with($orderNo, 'DEMO-')
                && $ofWsId !== '') {
                try {
                    if (!function_exists('launch_telemetry_track')) require_once __DIR__ . '/LaunchTelemetry.php';
                    launch_telemetry_track($ofWsId, 'first_order', [
                        'source' => 'payflow_order',
                        'order_no' => $orderNo,
                        'amount' => (float)$order['amount'],
                        'currency' => (string)$order['currency'],
                        'channel' => (string)$order['channel'],
                    ]);
                } catch (\Throwable $e) {}
            }
            return $res;
        }, str_starts_with($orderNo, 'cart_') ? [DATA_DIR . '/shop/orders.json'] : []);
    }

    /**
     * 支付成功欢迎邮件（权益 + 交付/下载 + 收据信息；走透明投递：有 SMTP 真发，否则入发件队列）
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed> $opts
     * @param array<string,mixed>|null $delivery
     * @return array<string,mixed>
     */
    function pf_send_purchase_welcome(array $order, array $opts = [], ?array $delivery = null, string $level = 'pro'): array
    {
        $orderNo = (string)($order['order_no'] ?? '');
        if ($orderNo === '' || !empty($order['is_demo']) || str_starts_with($orderNo, 'DEMO-')) {
            return ['ok' => false, 'error' => 'demo_or_missing_order'];
        }
        $to = strtolower(trim((string)($order['email'] ?? '')));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'invalid_email'];
        }
        if (!function_exists('ae_deliver_message')) require_once __DIR__ . '/ActionExecutor.php';
        if (!function_exists('ae_deliver_message')) return ['ok' => false, 'error' => 'delivery_unavailable'];

        $siteName = 'OpenFlow';
        $baseUrl = '';
        try {
            if (function_exists('site_config_get')) {
                $siteName = trim((string)site_config_get('site_name')) ?: $siteName;
                $baseUrl = rtrim((string)site_config_get('site_url'), '/');
            }
        } catch (\Throwable $e) {}
        if ($baseUrl === '' && defined('SITE_URL')) $baseUrl = 'https:' . (string)SITE_URL;

        $product = (string)($order['product_slug'] ?? '');
        $amount = number_format((float)($order['amount'] ?? 0), 2, '.', '');
        $currency = strtoupper((string)($order['currency'] ?? 'CNY'));
        $subject = '【' . $siteName . '】订单 ' . $orderNo . ' 已支付，权益已开通';
        $rows = '<tr><td style="padding:4px 10px 4px 0;color:#6b6580">订单号</td><td>' . htmlspecialchars($orderNo, ENT_QUOTES, 'UTF-8') . '</td></tr>'
            . '<tr><td style="padding:4px 10px 4px 0;color:#6b6580">商品</td><td>' . htmlspecialchars($product, ENT_QUOTES, 'UTF-8') . '</td></tr>'
            . '<tr><td style="padding:4px 10px 4px 0;color:#6b6580">金额</td><td>' . htmlspecialchars($currency, ENT_QUOTES, 'UTF-8') . ' ' . $amount . '</td></tr>'
            . '<tr><td style="padding:4px 10px 4px 0;color:#6b6580">权益等级</td><td>' . htmlspecialchars($level, ENT_QUOTES, 'UTF-8') . '（已自动开通）</td></tr>';
        $extra = '';
        if (is_array($delivery) && !empty($delivery)) {
            if (!empty($delivery['license_key'])) {
                $extra .= '<p style="margin:10px 0 4px"><strong>License Key：</strong><code>' . htmlspecialchars((string)$delivery['license_key'], ENT_QUOTES, 'UTF-8') . '</code></p>';
            }
            if (!empty($delivery['download_url'])) {
                $dl = (string)$delivery['download_url'];
                if (str_starts_with($dl, '/') && $baseUrl !== '') $dl = $baseUrl . $dl;
                $extra .= '<p style="margin:6px 0"><a href="' . htmlspecialchars($dl, ENT_QUOTES, 'UTF-8') . '">下载 / 领取交付物 →</a></p>';
            }
            if (!empty($delivery['invoice_no'])) {
                $extra .= '<p style="margin:6px 0;color:#6b6580">发票号：' . htmlspecialchars((string)$delivery['invoice_no'], ENT_QUOTES, 'UTF-8') . '</p>';
            }
        }
        $memberUrl = $baseUrl !== '' ? $baseUrl . '/member' : '/member';
        $html = '<div style="font-family:-apple-system,BlinkMacSystemFont,PingFang SC,Segoe UI,sans-serif;max-width:600px;margin:0 auto;color:#1a1625;line-height:1.7">'
            . '<h2 style="margin:0 0 8px">感谢购买，你的权益已自动开通 🎉</h2>'
            . '<p style="color:#6b6580;margin:0 0 12px">欢迎加入 ' . htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . '，下面是你的订单与交付信息：</p>'
            . '<table style="border-collapse:collapse;font-size:14px">' . $rows . '</table>'
            . $extra
            . '<p style="margin:16px 0"><a href="' . htmlspecialchars($memberUrl, ENT_QUOTES, 'UTF-8') . '" style="display:inline-block;background:#1e1e1e;color:#ddff0e;padding:10px 16px;border-radius:9px;text-decoration:none;font-weight:700">进入我的会员中心 →</a></p>'
            . '<p style="color:#8a8498;font-size:12px">如已配置收据系统，可在会员中心查看 / 打印本次订单收据。回复本邮件可直接联系客服。</p>'
            . '</div>';
        $res = ae_deliver_message($to, $subject, $html, [
            'type' => 'payflow_welcome',
            'order_no' => $orderNo,
            'product_slug' => $product,
            'level' => $level,
            'amount' => (float)($order['amount'] ?? 0),
            'currency' => $currency,
        ]);
        return ['ok' => true, 'to' => $to, 'delivery_mode' => (string)($res['delivery_mode'] ?? 'outbox_queued'), 'outbox_id' => (string)($res['outbox_id'] ?? '')];
    }

    function pf_fulfill_order(array $order, array $opts): array {
        $orderNo = $order['order_no'];
        $now = $order['paid_at'];

        $level = trim((string)($opts['level'] ?? 'pro')) ?: 'pro';
        pf_entitlement_put([
            'email'      => (string)$order['email'],
            'active'     => true,
            'level'      => $level,
            'product'    => (string)$order['product_slug'],
            'order_no'   => $orderNo,
            'last_event' => 'order.paid',
            'expires_at' => (string)($opts['expires_at'] ?? ''),
            'updated_at' => $now,
        ]);

        // 虚拟货自动发货（签名下载 + License + 发票）
        $deliveryRes = pf_auto_deliver($order, $opts);

        // 若订单绑定了统一 Offer（全品类权益包），优先继承 Offer 的分佣比例与冻结天数
        $matchedOffer = null;
        if (is_file(__DIR__ . '/OfferCampaignBackbone.php')) {
            try {
                require_once __DIR__ . '/OfferCampaignBackbone.php';
                $oKey = trim((string)($order['offer_id'] ?? '')) ?: trim((string)($order['product_slug'] ?? ''));
                if ($oKey !== '') $matchedOffer = of_offer_get($oKey);
            } catch (\Throwable $e) {}
        }

        // 推荐归因 → 生成冻结佣金（默认冻结 14 天防退款套利）
        $commission = null;
        if (!empty($order['ref_code']) && (float)$order['amount'] > 0.0) {
            $rate = isset($opts['commission_rate'])
                ? (float)$opts['commission_rate']
                : ($matchedOffer ? (float)$matchedOffer['commission_rate'] : 0.20);
            $freezeDays = isset($opts['freeze_days'])
                ? max(0, (int)$opts['freeze_days'])
                : ($matchedOffer ? max(0, (int)$matchedOffer['freeze_days']) : 14);
            $cRes = pf_commission_record(
                (string)$order['ref_code'],
                (string)($opts['partner_email'] ?? ''),
                $orderNo,
                (string)$order['email'],
                (float)$order['amount'],
                $rate,
                $freezeDays
            );
            $commission = $cRes['commission'] ?? null;
        }

        // 统一 Offer 全品类多态权益自动履约（课程/会员/数字产品/咨询/社群/实体组合包）
        $offerGrants = [];
        if ($matchedOffer && function_exists('of_offer_fulfill_order')) {
            try {
                $ofRes = of_offer_fulfill_order($order, $opts);
                $offerGrants = (array)($ofRes['grants'] ?? []);
            } catch (\Throwable $e) {}
        }

        // 广播全生态 EventBus（驱动 LearnFlow 按 SKU 自动开课 + UserLoop 实名归因与复购旅程）
        if (class_exists('EventBus')) {
            EventBus::publish('commerce.order.paid', [
                'order_no'    => $orderNo,
                'email'       => (string)$order['email'],
                'product'     => (string)$order['product_slug'],
                'offer_id'    => (string)($order['offer_id'] ?? ($matchedOffer['id'] ?? '')),
                'campaign_id' => (string)($order['campaign_id'] ?? ''),
                'amount'      => (float)$order['amount'],
                'level'       => $level,
                'ref_code'    => (string)$order['ref_code'],
                'raw_type'    => 'order.paid',
                'products'    => $opts['products'] ?: [$order['product_slug']],
            ], 'plugin:payflow-commerce', 'pf_native_paid:' . $orderNo);
        }

        // 支付成功欢迎邮件 / 交付通知（非演示订单；透明投递：有 SMTP 真发，否则入发件队列）
        $welcome = ['ok' => false, 'error' => 'skipped'];
        try {
            $welcome = pf_send_purchase_welcome($order, $opts, is_array($deliveryRes['delivery'] ?? null) ? $deliveryRes['delivery'] : null, $level);
        } catch (\Throwable $e) {}

        // V5 工作空间成单反馈：广告转化 CAPI（PII 哈希）+ 多触点归因购买触点（跳过演示订单）
        $ofWsId = function_exists('workspace_current_id') ? workspace_current_id() : '';
        if ($ofWsId !== '' && empty($order['is_demo']) && !str_starts_with((string)$orderNo, 'DEMO-')) {
            try {
                require_once __DIR__ . '/ConversionApi.php';
                if (function_exists('conv_track')) {
                    conv_track([
                        'event_name' => 'purchase',
                        'user_id'    => (string)($opts['visitor_id'] ?? $order['email']),
                        'order_id'   => (string)$orderNo,
                        'email'      => (string)$order['email'],
                        'phone'      => (string)($opts['phone'] ?? ''),
                        'value'      => (float)$order['amount'],
                        'currency'   => (string)($order['currency'] ?? 'CNY'),
                        'click_id'   => (string)($opts['click_id'] ?? ''),
                    ]);
                }
                require_once __DIR__ . '/AttributionModel.php';
                if (class_exists('AttributionModel')) {
                    $campaignId = (string)($order['campaign_id'] ?? '');
                    $utmSource = trim((string)($opts['utm_source'] ?? ''));
                    AttributionModel::addTouchpoint([
                        'user_id'  => (string)$order['email'],
                        'source'   => $utmSource !== '' ? $utmSource : ($campaignId !== '' ? $campaignId : 'payflow'),
                        'medium'   => trim((string)($opts['utm_medium'] ?? 'payflow')) ?: 'payflow',
                        'campaign' => $campaignId,
                        'page'     => '/checkout',
                        'event'    => 'purchase',
                        'value'    => (float)$order['amount'],
                    ]);
                }
            } catch (\Throwable $e) {
                // 旁路失败不影响订单履约
            }
        }

        // 成交反哺：CDP LTV + 成交真相账本（幂等；只写数据，不触发任何自动化或对外消息）
        if (empty($order['is_demo']) && !str_starts_with((string)$orderNo, 'DEMO-')) {
            try {
                pf_growth_record_conversion($order, $opts);
            } catch (\Throwable $e) {
                // 旁路失败不影响订单履约
            }
        }

        $refreshed = Database::query("SELECT * FROM pf_orders WHERE order_no = ? LIMIT 1", [$orderNo]);
        return [
            'ok'           => true,
            'deduped'      => false,
            'order'        => $refreshed[0] ?? $order,
            'delivery'     => $deliveryRes['delivery'] ?? null,
            'commission'   => $commission,
            'offer_grants' => $offerGrants,
            'welcome'      => $welcome,
        ];
    }

    /**
     * 订单退款（幂等）→ 权益降级 free + 关联冻结佣金回扣 clawed_back + 广播 commerce.refunded（触发 LearnFlow 自动撤权）
     *
     * @return array<string,mixed>
     */
    /** 订单累计已退金额 */
    function pf_order_refunded_amount(array $order): float {
        return round(max(0.0, (float)($order['refund_amount'] ?? 0)), 2);
    }

    /** 订单还可退金额 */
    function pf_order_refundable(array $order): float {
        return round(max(0.0, (float)($order['amount'] ?? 0) - pf_order_refunded_amount($order)), 2);
    }

    /**
     * 订单退款（幂等）。
     *   · $amount <= 0 或 >= 可退余额 → 全额退款：撤权 + 回扣佣金 + 停订阅 + 广播 commerce.refunded
     *   · 0 < $amount < 可退余额 → 部分退款：只退钱、保留权益，佣金按比例回扣，广播 commerce.partially_refunded
     * 两种情况都按**实际退款金额**回冲 CDP LTV 与成交账本。
     * 非人工收款渠道的部分退款必须带 $ref（渠道退款凭证号），避免把没在渠道发生的退款记成已退。
     */
    function pf_order_refund(string $orderNo, string $reason = '', float $amount = 0, string $ref = ''): array {
        pf_commerce_ensure();
        $order = Database::query('SELECT * FROM pf_orders WHERE order_no = ? LIMIT 1', [$orderNo])[0] ?? null;
        if (!$order) return ['ok' => false, 'error' => 'order_not_found'];

        if ((string)($order['status'] ?? '') !== 'paid') {
            // 非已支付：交给原状态机（幂等 / 非法跃迁）
            $res = pf_transition_order($orderNo, 'refunded', ['reason' => $reason]);
            if (!empty($res['ok']) && empty($res['deduped'])) {
                try { pf_growth_reverse_conversion($orderNo, (array)($res['order'] ?? [])); } catch (\Throwable $e) {}
            }
            return $res;
        }

        $refundable = pf_order_refundable($order);
        if ($refundable <= 0) {
            return ['ok' => true, 'deduped' => true, 'order_no' => $orderNo, 'amount' => 0.0, 'partial' => false];
        }

        $channel = strtolower(trim((string)($order['channel'] ?? 'manual')));
        $want = $amount > 0 ? round($amount, 2) : $refundable;
        $partial = $want < ($refundable - 0.005);

        if ($partial && $channel !== 'manual' && trim($ref) === '') {
            return ['ok' => false, 'error' => '渠道订单部分退款需填写渠道退款凭证号（ref）'];
        }

        if (!$partial) {
            $res = pf_transition_order($orderNo, 'refunded', ['reason' => $reason]);
            if (!empty($res['ok']) && empty($res['deduped'])) {
                try {
                    Database::execute(
                        "UPDATE pf_orders SET refund_amount = ?, refund_reason = ?, refund_ref = ? WHERE order_no = ?",
                        [(float)($order['amount'] ?? 0), $reason, trim($ref), $orderNo]
                    );
                } catch (\Throwable $e) {}
                try { pf_growth_reverse_conversion($orderNo, (array)($res['order'] ?? $order), $refundable); } catch (\Throwable $e) {}
            }
            return $res + ['amount' => $refundable, 'partial' => false];
        }

        // ── 部分退款：只退钱，保留权益 ──
        $now = date('c');
        $newTotal = round(pf_order_refunded_amount($order) + $want, 2);
        Database::execute(
            "UPDATE pf_orders SET refund_amount = ?, refund_reason = ?, refund_ref = ?, updated_at = ? WHERE order_no = ? AND status = 'paid'",
            [$newTotal, $reason, trim($ref), $now, $orderNo]
        );

        // 佣金按比例回扣（未提现部分）；扣到 0 直接置 clawed_back
        try {
            $cRows = Database::query("SELECT * FROM pf_commissions WHERE order_no = ? LIMIT 1", [$orderNo]);
            if ($cRows) {
                $c = $cRows[0];
                $paid = (float)($order['amount'] ?? 0);
                $back = $paid > 0 ? round((float)$c['commission_amount'] * $want / $paid, 2) : 0.0;
                $left = round(max(0.0, (float)$c['commission_amount'] - $back), 2);
                $st = $left <= 0 ? 'clawed_back' : (string)$c['status'];
                Database::execute(
                    "UPDATE pf_commissions SET commission_amount = ?, status = ?, updated_at = ? WHERE order_no = ?",
                    [$left, $st, $now, $orderNo]
                );
            }
        } catch (\Throwable $e) {}

        if (class_exists('EventBus')) {
            try {
                EventBus::publish('commerce.partially_refunded', [
                    'order_no'       => $orderNo,
                    'email'          => (string)$order['email'],
                    'product'        => (string)$order['product_slug'],
                    'amount'         => $want,
                    'refunded_total' => $newTotal,
                    'reason'         => $reason,
                    'ref'            => trim($ref),
                    'raw_type'       => 'order.partially_refunded',
                ], 'plugin:payflow-commerce', 'pf_native_partial_refund:' . $orderNo . ':' . $newTotal);
            } catch (\Throwable $e) {}
        }

        try { pf_growth_reverse_conversion($orderNo, $order, $want); } catch (\Throwable $e) {}

        return [
            'ok'             => true,
            'deduped'        => false,
            'partial'        => true,
            'order_no'       => $orderNo,
            'status'         => 'paid',
            'amount'         => $want,
            'refunded_total' => $newTotal,
            'refundable'     => round(max(0.0, (float)($order['amount'] ?? 0) - $newTotal), 2),
        ];
    }

    /**
     * 拒付 / 撤权（chargeback）：资金被渠道扣回，权益必须撤销，财务按剩余金额回冲。
     * 幂等；已拒付直接返回 deduped。非人工渠道需带 $ref（渠道争议 / 拒付编号）。
     */
    function pf_order_chargeback(string $orderNo, string $reason = '', string $ref = ''): array {
        pf_commerce_ensure();
        $order = Database::query('SELECT * FROM pf_orders WHERE order_no = ? LIMIT 1', [$orderNo])[0] ?? null;
        if (!$order) return ['ok' => false, 'error' => 'order_not_found'];

        $status = (string)($order['status'] ?? '');
        if ($status === 'chargeback') {
            return ['ok' => true, 'deduped' => true, 'order_no' => $orderNo, 'status' => 'chargeback'];
        }
        if (!in_array($status, ['paid', 'refunded'], true)) {
            return ['ok' => false, 'error' => 'invalid_order_transition'];
        }

        $channel = strtolower(trim((string)($order['channel'] ?? 'manual')));
        if ($channel !== 'manual' && trim($ref) === '') {
            return ['ok' => false, 'error' => '渠道订单拒付需填写渠道争议/拒付编号（ref）'];
        }

        $now = date('c');
        $remaining = $status === 'paid' ? pf_order_refundable($order) : 0.0;

        // 撤权 + 回扣佣金 + 停订阅 + Offer 权益撤销（复用退款撤销链路，会广播 commerce.refunded 触发 LearnFlow 撤权）
        $revokeOrder = $order;
        $revokeOrder['refunded_at'] = $now;
        $res = pf_revoke_order($revokeOrder, $reason !== '' ? ('chargeback:' . $reason) : 'chargeback');

        Database::execute(
            "UPDATE pf_orders SET status = 'chargeback', chargeback_at = ?, dispute_reason = ?, dispute_ref = ?, updated_at = ? WHERE order_no = ?",
            [$now, $reason, trim($ref), $now, $orderNo]
        );

        if (class_exists('EventBus')) {
            try {
                EventBus::publish('commerce.chargeback', [
                    'order_no' => $orderNo,
                    'email'    => (string)$order['email'],
                    'product'  => (string)$order['product_slug'],
                    'amount'   => $remaining,
                    'reason'   => $reason,
                    'ref'      => trim($ref),
                    'raw_type' => 'order.chargeback',
                ], 'plugin:payflow-commerce', 'pf_native_chargeback:' . $orderNo);
            } catch (\Throwable $e) {}
        }

        if ($remaining > 0) {
            try { pf_growth_reverse_conversion($orderNo, $order, $remaining); } catch (\Throwable $e) {}
        }

        return [
            'ok'                      => true,
            'deduped'                 => false,
            'order_no'                => $orderNo,
            'status'                  => 'chargeback',
            'amount'                  => $remaining,
            'cancelled_subscriptions' => (int)($res['cancelled_subscriptions'] ?? 0),
        ];
    }

    function pf_revoke_order(array $order, string $reason): array {
        $orderNo = $order['order_no'];
        $now = $order['refunded_at'];
        pf_order_entitlement_revoke((string)$order['email'], (string)$orderNo, 'order.refunded', (string)$now);

        // 回扣尚未提现的佣金（frozen / available → clawed_back）
        Database::execute(
            "UPDATE pf_commissions SET status = 'clawed_back', updated_at = ? WHERE order_no = ? AND status IN ('frozen','available')",
            [$now, $orderNo]
        );

        // 二期 9：退款与订阅联动 —— 停止该客户同商品下所有活跃/重试/宽限期订阅，避免退款后继续扣费
        $cancelledSubs = 0;
        try {
            $subEmail = strtolower(trim((string)($order['email'] ?? '')));
            $subProd = trim((string)($order['product_slug'] ?? ''));
            if ($subEmail !== '' && $subProd !== '') {
                $matchSubs = Database::query(
                    "SELECT id FROM pf_subscriptions WHERE lower(email) = ? AND product_slug = ? AND status IN ('active','past_due','grace','pending_cancel')",
                    [$subEmail, $subProd]
                );
                if ($matchSubs) {
                    $cReason = $reason !== '' ? ('refund:' . $reason) : ('refund:' . $orderNo);
                    Database::execute(
                        "UPDATE pf_subscriptions SET status = 'cancelled', auto_renew = 0, cancel_at = ?, cancel_reason = ?, updated_at = ?
                         WHERE lower(email) = ? AND product_slug = ? AND status IN ('active','past_due','grace','pending_cancel')",
                        [$now, $cReason, $now, $subEmail, $subProd]
                    );
                    $cancelledSubs = count($matchSubs);
                }
            }
        } catch (\Throwable $e) {}

        // 对称撤销该订单通过 Offer 发放的所有多态权益（含课程/会员订阅/咨询/社群/数字/实体）
        if (is_file(__DIR__ . '/OfferCampaignBackbone.php')) {
            try {
                require_once __DIR__ . '/OfferCampaignBackbone.php';
                of_offer_revoke_order($order, $reason);
            } catch (\Throwable $e) {}
        }

        if (class_exists('EventBus')) {
            EventBus::publish('commerce.refunded', [
                'order_no'                => $orderNo,
                'email'                   => (string)$order['email'],
                'product'                 => (string)$order['product_slug'],
                'amount'                  => (float)$order['amount'],
                'reason'                  => $reason,
                'cancelled_subscriptions' => $cancelledSubs,
                'raw_type'                => 'order.refunded',
            ], 'plugin:payflow-commerce', 'pf_native_refund:' . $orderNo);
        }

        return [
            'ok'                      => true,
            'deduped'                 => false,
            'order_no'                => $orderNo,
            'status'                  => 'refunded',
            'cancelled_subscriptions' => $cancelledSubs,
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 三、订阅自动续费单 + 1/3/5 天失败重试 + 宽限期降级
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 创建订阅
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    function pf_subscription_create(array $in, ?int $nowTs = null): array {
        pf_commerce_ensure();
        $email = strtolower(trim((string)($in['email'] ?? '')));
        $product = trim((string)($in['product_slug'] ?? ''));
        if ($email === '' || $product === '') return ['ok' => false, 'error' => '需要提供 email 与 product_slug'];

        $now = $nowTs ?? time();
        $planDays = max(1, (int)($in['plan_days'] ?? 30));
        $amount = max(0.0, round((float)($in['amount'] ?? 0), 2));
        $channelIn = (string)($in['channel'] ?? '');
        $channel = (isset(PF_PAYMENT_CHANNELS[$channelIn]) || $channelIn === 'stripe') ? $channelIn : 'manual';
        $id = trim((string)($in['id'] ?? '')) ?: ('sub_' . substr(bin2hex(random_bytes(6)), 0, 10));
        $periodEnd = trim((string)($in['current_period_end'] ?? '')) ?: gmdate('Y-m-d\TH:i:s\Z', $now + $planDays * 86400);
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $now);
        $memberId = trim((string)($in['member_id'] ?? ''));
        $planId = trim((string)($in['plan_id'] ?? $product));
        $autoRenew = array_key_exists('auto_renew', $in) ? (!empty($in['auto_renew']) ? 1 : 0) : 1;
        $status = in_array((string)($in['status'] ?? 'active'), ['active', 'past_due', 'grace', 'pending_cancel', 'downgraded', 'expired', 'cancelled'], true)
            ? (string)($in['status'] ?? 'active')
            : 'active';
        $cancelAt = trim((string)($in['cancel_at'] ?? ''));
        $cancelReason = trim((string)($in['cancel_reason'] ?? ''));
        $source = trim((string)($in['source'] ?? 'payflow')) ?: 'payflow';

        Database::execute(
            "INSERT OR REPLACE INTO pf_subscriptions
             (id, email, product_slug, plan_days, amount, channel, status, current_period_end, retry_count, next_retry_at, grace_until, member_id, plan_id, auto_renew, cancel_at, cancel_reason, last_reminder, source, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,0,'','',?,?,?,?,?,'',?,?,?)",
            [$id, $email, $product, $planDays, $amount, $channel, $status, $periodEnd, $memberId, $planId, $autoRenew, $cancelAt, $cancelReason, $source, $nowIso, $nowIso]
        );
        if (in_array($status, ['active', 'pending_cancel'], true)) {
            pf_entitlement_put([
                'email'      => $email,
                'active'     => true,
                'level'      => (string)($in['level'] ?? 'pro'),
                'product'    => $product,
                'order_no'   => $id,
                'last_event' => 'subscription.created',
                'expires_at' => $periodEnd,
                'updated_at' => $nowIso,
            ]);
        }

        $rows = Database::query("SELECT * FROM pf_subscriptions WHERE id = ? LIMIT 1", [$id]);
        return ['ok' => true, 'subscription' => $rows[0] ?? []];
    }

    /**
     * 订阅续费心跳：处理到期续费单、1/3/5 天失败重试与宽限期降级
     *
     * @param callable|null $chargeFn  fn(array $sub): bool（返回 true 表示扣款成功，false 表示扣款失败）
     * @return array{renewed:int,retried:int,downgraded:int,details:list<array<string,mixed>>}
     */
    function pf_subscription_process_due(?int $nowTs = null, ?callable $chargeFn = null, int $graceDays = 2): array {
        pf_commerce_ensure();
        $now = $nowTs ?? time();
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $now);
        $subs = Database::query("SELECT * FROM pf_subscriptions WHERE status IN ('active','past_due','grace','pending_cancel') ORDER BY updated_at ASC");

        $renewed = 0;
        $retried = 0;
        $downgraded = 0;
        $expired = 0;
        $cancelled = 0;
        $details = [];

        foreach ($subs as $sub) {
            $status = (string)$sub['status'];
            $endTs = strtotime((string)$sub['current_period_end']) ?: 0;
            $retryAtTs = !empty($sub['next_retry_at']) ? (strtotime((string)$sub['next_retry_at']) ?: 0) : 0;
            $graceTs = !empty($sub['grace_until']) ? (strtotime((string)$sub['grace_until']) ?: 0) : 0;
            $cancelAtStr = (string)($sub['cancel_at'] ?? '');
            $cancelTs = $cancelAtStr !== '' ? (strtotime($cancelAtStr) ?: $endTs) : $endTs;
            $autoRenew = !array_key_exists('auto_renew', $sub) || (int)$sub['auto_renew'] !== 0;

            // 0. 待取消订阅（pending_cancel）到期后正式终止并回收权益
            if ($status === 'pending_cancel' && $cancelTs > 0 && $now >= $cancelTs) {
                $changed = txn_run(static function () use ($sub, $nowIso) {
                    if (!Database::execute(
                        "UPDATE pf_subscriptions SET status='cancelled', auto_renew=0, updated_at=? WHERE id=? AND status='pending_cancel'",
                        [$nowIso, $sub['id']]
                    )) return false;
                    pf_entitlement_revoke_where((string)$sub['email'], (string)$sub['product_slug'], (string)$sub['id'], (string)$sub['current_period_end'], 'subscription.canceled', (string)$nowIso);
                    return true;
                });
                if ($changed) {
                    if (!empty($sub['member_id']) && function_exists('pf_sub_mirror_to_legacy')) {
                        pf_sub_mirror_to_legacy((string)$sub['id']);
                    }
                    if (class_exists('EventBus')) {
                        EventBus::publish('commerce.subscription.updated', [
                            'subscription_id' => (string)$sub['id'],
                            'email'           => (string)$sub['email'],
                            'product'         => (string)$sub['product_slug'],
                            'status'          => 'cancelled',
                            'raw_type'        => 'subscription.canceled',
                        ], 'plugin:payflow-commerce', 'pf_sub_cancel:' . $sub['id'] . ':' . date('Ymd', $now));
                    }
                    $cancelled++;
                    $details[] = ['id' => (string)$sub['id'], 'action' => 'cancelled_by_expiry'];
                }
                continue;
            }
            if ($status === 'pending_cancel') continue;

            // 0b. 非自动续费订阅（auto_renew=0）到期后自然过期并回收权益
            if ($status === 'active' && !$autoRenew && $endTs > 0 && $now >= $endTs) {
                $changed = txn_run(static function () use ($sub, $nowIso) {
                    if (!Database::execute(
                        "UPDATE pf_subscriptions SET status='expired', updated_at=? WHERE id=? AND status='active' AND auto_renew=0",
                        [$nowIso, $sub['id']]
                    )) return false;
                    pf_entitlement_revoke_where((string)$sub['email'], (string)$sub['product_slug'], (string)$sub['id'], (string)$sub['current_period_end'], 'subscription.expired', (string)$nowIso);
                    return true;
                });
                if ($changed) {
                    if (!empty($sub['member_id']) && function_exists('pf_sub_mirror_to_legacy')) {
                        pf_sub_mirror_to_legacy((string)$sub['id']);
                    }
                    if (class_exists('EventBus')) {
                        EventBus::publish('commerce.subscription.updated', [
                            'subscription_id' => (string)$sub['id'],
                            'email'           => (string)$sub['email'],
                            'product'         => (string)$sub['product_slug'],
                            'status'          => 'expired',
                            'raw_type'        => 'subscription.expired',
                        ], 'plugin:payflow-commerce', 'pf_sub_exp:' . $sub['id'] . ':' . date('Ymd', $now));
                    }
                    $expired++;
                    $details[] = ['id' => (string)$sub['id'], 'action' => 'expired'];
                }
                continue;
            }

            $charger = $chargeFn;
            if ($charger === null && class_exists('PluginSystem')) {
                $charger = PluginSystem::apply_filters('payflow_subscription_charger', null, $sub);
            }
            // 旧版可能在未代扣时已误入宽限期，不继续自动撤权。
            if ($status === 'grace' && $graceTs > 0 && $now >= $graceTs) {
                if (!is_callable($charger)) {
                    $details[] = ['id' => $sub['id'], 'action' => 'charge_unavailable'];
                    continue;
                }
                $changed = txn_run(static function () use ($sub, $nowIso) {
                    if (!Database::execute("UPDATE pf_subscriptions SET status='downgraded', updated_at=? WHERE id=? AND status='grace' AND grace_until=?",
                        [$nowIso, $sub['id'], $sub['grace_until']])) return false;
                    pf_entitlement_revoke_where((string)$sub['email'], (string)$sub['product_slug'], (string)$sub['id'], (string)$sub['current_period_end'], 'subscription.expired', (string)$nowIso);
                    return true;
                });
                if (!$changed) continue;
                if (class_exists('EventBus')) {
                    EventBus::publish('commerce.subscription.updated', [
                        'subscription_id' => (string)$sub['id'],
                        'email'           => (string)$sub['email'],
                        'product'         => (string)$sub['product_slug'],
                        'status'          => 'downgraded',
                        'raw_type'        => 'subscription.expired',
                    ], 'plugin:payflow-commerce', 'pf_sub_down:' . $sub['id'] . ':' . date('Ymd', $now));
                }
                $downgraded++;
                $details[] = ['id' => (string)$sub['id'], 'action' => 'downgraded'];
                continue;
            }

            // 2. 判断本轮是否到期（active 且 current_period_end <= now；或 past_due 且 next_retry_at <= now）
            $shouldCharge = ($status === 'active' && $endTs > 0 && $now >= $endTs)
                || ($status === 'past_due' && $retryAtTs > 0 && $now >= $retryAtTs);
            if (!$shouldCharge) continue;
            if ($charger === null && function_exists('pf_alipay_charger')) {
                $charger = pf_alipay_charger($sub, $now);
            }

            // 处理器必须按此键幂等代扣。未配置、等待确认和明确拒付是不同的结果。
            $sub['idempotency_key'] = 'renew:' . $sub['id'] . ':' . $sub['current_period_end'] . ':' . $sub['retry_count'];
            try {
                $ok = is_callable($charger) ? $charger($sub) : null;
            } catch (Throwable $e) {
                $details[] = ['id' => $sub['id'], 'action' => 'charge_unknown'];
                continue;
            }
            if (!is_bool($ok)) {
                $details[] = ['id' => $sub['id'], 'action' => 'charge_unavailable'];
                continue;
            }
            if ($ok) {
                $renewOrderNo = 'RNW-' . $sub['id'] . '-' . $endTs;
                $anchor = function_exists('pf_gateway_op') && pf_gateway_op($renewOrderNo, 'payment') ? $endTs : $now;
                $newEnd = gmdate('Y-m-d\TH:i:s\Z', $anchor + max(1, (int)$sub['plan_days']) * 86400);
                $changed = txn_run(static function () use ($sub, $newEnd, $nowIso, $renewOrderNo) {
                    if (!Database::execute("UPDATE pf_subscriptions SET status='active', current_period_end=?, retry_count=0, next_retry_at='', grace_until='', updated_at=?
                        WHERE id=? AND current_period_end=? AND status=? AND retry_count=?",
                        [$newEnd, $nowIso, $sub['id'], $sub['current_period_end'], $sub['status'], $sub['retry_count']])) return false;
                    $created = pf_order_create(['order_no' => $renewOrderNo, 'email' => $sub['email'],
                        'product_slug' => $sub['product_slug'], 'amount' => $sub['amount'], 'channel' => $sub['channel']]);
                    if (!$created['ok'] || !pf_order_mark_paid($renewOrderNo, ['expires_at' => $newEnd])['ok']) {
                        throw new RuntimeException('续费入账失败');
                    }
                    return true;
                });
                if (!$changed) continue;
                $renewed++;
                $details[] = ['id' => (string)$sub['id'], 'action' => 'renewed', 'order_no' => $renewOrderNo, 'next_end' => $newEnd];
            } else {
                $nextRetryNum = (int)$sub['retry_count'] + 1;
                if (isset(PF_RETRY_SCHEDULE_DAYS[$nextRetryNum])) {
                    $waitDays = PF_RETRY_SCHEDULE_DAYS[$nextRetryNum];
                    $nextRetryAt = gmdate('Y-m-d\TH:i:s\Z', $now + $waitDays * 86400);
                    if (!Database::execute(
                        "UPDATE pf_subscriptions SET status = 'past_due', retry_count = ?, next_retry_at = ?, updated_at = ? WHERE id = ? AND current_period_end=? AND retry_count=? AND status=?",
                        [$nextRetryNum, $nextRetryAt, $nowIso, $sub['id'], $sub['current_period_end'], $sub['retry_count'], $status]
                    )) continue;
                    $retried++;
                    $details[] = ['id' => (string)$sub['id'], 'action' => 'retry_scheduled', 'attempt' => $nextRetryNum, 'wait_days' => $waitDays, 'next_retry_at' => $nextRetryAt];
                } else {
                    // 3 次重试（1/3/5 天）全部失败 → 进入宽限期，宽限期满即自动降级
                    $graceUntil = gmdate('Y-m-d\TH:i:s\Z', $now + max(1, $graceDays) * 86400);
                    if (!Database::execute(
                        "UPDATE pf_subscriptions SET status = 'grace', retry_count = ?, next_retry_at = '', grace_until = ?, updated_at = ? WHERE id = ? AND current_period_end=? AND retry_count=? AND status=?",
                        [$nextRetryNum, $graceUntil, $nowIso, $sub['id'], $sub['current_period_end'], $sub['retry_count'], $status]
                    )) continue;
                    $retried++;
                    $details[] = ['id' => (string)$sub['id'], 'action' => 'entered_grace', 'grace_until' => $graceUntil];
                }
            }
        }

        return ['renewed' => $renewed, 'retried' => $retried, 'downgraded' => $downgraded, 'expired' => $expired, 'cancelled' => $cancelled, 'details' => $details];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 四、推荐归因 → 佣金冻结 / 解冻 → 提现审批 + /partner 业绩汇总
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 记录一笔冻结佣金（幂等按 order_no）
     *
     * @return array<string,mixed>
     */
    function pf_commission_record(
        string $partnerCode,
        string $partnerEmail,
        string $orderNo,
        string $buyerEmail,
        float $orderAmount,
        float $rate = 0.20,
        int $freezeDays = 14,
        ?int $nowTs = null
    ): array {
        pf_commerce_ensure();
        $partnerCode = trim($partnerCode);
        if ($partnerCode === '' || $orderNo === '') return ['ok' => false, 'error' => 'missing_partner_or_order'];
        $now = $nowTs ?? time();
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $now);
        $rate = max(0.01, min(0.80, $rate));
        $commAmt = round($orderAmount * $rate, 2);
        $freezeUntil = gmdate('Y-m-d\TH:i:s\Z', $now + max(0, $freezeDays) * 86400);
        $status = $freezeDays === 0 ? 'available' : 'frozen';
        $id = 'com_' . substr(hash('sha256', $orderNo), 0, 12);

        Database::execute(
            "INSERT OR IGNORE INTO pf_commissions
             (id, partner_code, partner_email, order_no, buyer_email, order_amount, rate, commission_amount, status, freeze_until, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
            [$id, $partnerCode, strtolower(trim($partnerEmail)), $orderNo, strtolower(trim($buyerEmail)), $orderAmount, $rate, $commAmt, $status, $freezeUntil, $nowIso, $nowIso]
        );
        $rows = Database::query("SELECT * FROM pf_commissions WHERE order_no = ? LIMIT 1", [$orderNo]);
        return ['ok' => true, 'commission' => $rows[0] ?? []];
    }

    /**
     * 将冻结期满的佣金批量解冻为 available
     */
    function pf_commission_unfreeze(?int $nowTs = null): int {
        pf_commerce_ensure();
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs ?? time());
        $conn = Database::conn();
        $st = $conn->prepare("UPDATE pf_commissions SET status = 'available', updated_at = ? WHERE status = 'frozen' AND freeze_until <= ?");
        $st->execute([$nowIso, $nowIso]);
        return $st->rowCount();
    }

    /**
     * 推广伙伴业绩汇总（支撑 /partner 公开业绩页与 MCP 查询）
     *
     * @return array<string,mixed>
     */
    function pf_partner_summary(string $partnerCode): array {
        pf_commerce_ensure();
        $code = trim($partnerCode);
        $rows = Database::query("SELECT * FROM pf_commissions WHERE partner_code = ? ORDER BY created_at DESC", [$code]);
        $wds = Database::query("SELECT * FROM pf_withdrawals WHERE partner_code = ? ORDER BY created_at DESC", [$code]);

        $frozen = 0.0;
        $available = 0.0;
        $withdrawn = 0.0;
        $clawed = 0.0;
        $gmv = 0.0;
        foreach ($rows as $r) {
            $amt = (float)$r['commission_amount'];
            $st = (string)$r['status'];
            if ($st !== 'clawed_back') $gmv += (float)$r['order_amount'];
            if ($st === 'frozen') $frozen += $amt;
            elseif ($st === 'available') $available += $amt;
            elseif ($st === 'withdrawn') $withdrawn += $amt;
            elseif ($st === 'clawed_back') $clawed += $amt;
        }
        $pendingWd = 0.0;
        foreach ($wds as $w) {
            if (in_array((string)$w['status'], ['pending', 'approved'], true)) {
                $pendingWd += (float)$w['amount'];
            }
        }
        $withdrawable = max(0.0, round($available - $pendingWd, 2));

        return [
            'partner_code'  => $code,
            'orders_count'  => count($rows),
            'total_gmv'     => round($gmv, 2),
            'frozen'        => round($frozen, 2),
            'available'     => round($available, 2),
            'pending_wd'    => round($pendingWd, 2),
            'withdrawable'  => $withdrawable,
            'withdrawn'     => round($withdrawn, 2),
            'clawed_back'   => round($clawed, 2),
            'commissions'   => $rows,
            'withdrawals'   => $wds,
        ];
    }

    /**
     * 提交提现申请（严格校验可提现余额防超提）
     *
     * @return array<string,mixed>
     */
    function pf_withdrawal_request(string $partnerCode, float $amount, string $payoutAccount, string $partnerEmail = ''): array {
        pf_commerce_ensure();
        $amount = round($amount, 2);
        if ($partnerCode === '' || $amount <= 0.0 || trim($payoutAccount) === '') {
            return ['ok' => false, 'error' => '需要合法的伙伴码、提现金额与收款账号'];
        }
        $sum = pf_partner_summary($partnerCode);
        if ($amount > $sum['withdrawable']) {
            return ['ok' => false, 'error' => 'insufficient_withdrawable_balance', 'withdrawable' => $sum['withdrawable']];
        }
        $id = 'wd_' . substr(bin2hex(random_bytes(6)), 0, 10);
        $now = date('c');
        Database::execute(
            "INSERT INTO pf_withdrawals (id, partner_code, partner_email, amount, payout_account, status, operator, note, created_at, updated_at)
             VALUES (?,?,?,?,?,'pending','','',?,?)",
            [$id, $partnerCode, strtolower(trim($partnerEmail)), $amount, trim($payoutAccount), $now, $now]
        );
        return ['ok' => true, 'withdrawal_id' => $id, 'status' => 'pending', 'amount' => $amount];
    }

    /**
     * 管理员审批提现（approved / paid / rejected；标记 paid 时自动将对应 available 佣金置为 withdrawn）
     *
     * @return array<string,mixed>
     */
    function pf_withdrawal_decide(string $withdrawalId, string $decision, string $operator, string $note = ''): array {
        pf_commerce_ensure();
        if (!in_array($decision, ['approved', 'paid', 'rejected'], true)) {
            return ['ok' => false, 'error' => 'invalid_decision'];
        }
        $rows = Database::query("SELECT * FROM pf_withdrawals WHERE id = ? LIMIT 1", [$withdrawalId]);
        if (!$rows) return ['ok' => false, 'error' => 'withdrawal_not_found'];
        $wd = $rows[0];
        if (in_array((string)$wd['status'], ['paid', 'rejected'], true)) {
            return ['ok' => false, 'error' => 'already_finalized'];
        }
        $now = date('c');
        Database::execute(
            "UPDATE pf_withdrawals SET status = ?, operator = ?, note = ?, updated_at = ? WHERE id = ?",
            [$decision, $operator, $note, $now, $withdrawalId]
        );
        if ($decision === 'paid') {
            Database::execute(
                "UPDATE pf_commissions SET status = 'withdrawn', updated_at = ? WHERE partner_code = ? AND status = 'available'",
                [$now, (string)$wd['partner_code']]
            );
        }
        return ['ok' => true, 'withdrawal_id' => $withdrawalId, 'status' => $decision, 'operator' => $operator];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 五、按 API Key 限流 + 营收概览
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 滑动窗口按 API Key 限流（默认每分钟 60 次）
     *
     * @return array{allowed:bool,used:int,limit:int}
     */
    function pf_rate_limit_check(string $apiKey, int $limitPerMin = 60, ?int $nowTs = null): array {
        pf_commerce_ensure();
        $now = $nowTs ?? time();
        $windowStart = $now - 60;
        Database::execute("DELETE FROM pf_rate_hits WHERE hit_ts < ?", [$windowStart]);
        $cntRow = Database::query("SELECT COUNT(*) AS n FROM pf_rate_hits WHERE api_key = ? AND hit_ts >= ?", [$apiKey, $windowStart]);
        $used = (int)($cntRow[0]['n'] ?? 0);
        if ($used >= $limitPerMin) {
            return ['allowed' => false, 'used' => $used, 'limit' => $limitPerMin];
        }
        Database::execute("INSERT INTO pf_rate_hits (api_key, hit_ts) VALUES (?,?)", [$apiKey, $now]);
        return ['allowed' => true, 'used' => $used + 1, 'limit' => $limitPerMin];
    }

    /**
     * 全站营收与订阅/分销概览
     *
     * @return array<string,mixed>
     */
    function pf_revenue_summary(): array {
        pf_commerce_ensure();
        $paid = Database::query("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS total FROM pf_orders WHERE status = 'paid'");
        $ref = Database::query("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS total FROM pf_orders WHERE status = 'refunded'");
        $subs = Database::query("SELECT status, COUNT(*) AS cnt FROM pf_subscriptions GROUP BY status");
        $subBySt = [];
        foreach ($subs as $s) $subBySt[(string)$s['status']] = (int)$s['cnt'];
        $ents = Database::query("SELECT COUNT(*) AS cnt FROM pf_entitlements WHERE active = 1");
        $wdPending = Database::query("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS total FROM pf_withdrawals WHERE status = 'pending'");
        return [
            'paid_orders'        => (int)($paid[0]['cnt'] ?? 0),
            'gross_revenue'      => round((float)($paid[0]['total'] ?? 0), 2),
            'refunded_orders'    => (int)($ref[0]['cnt'] ?? 0),
            'refunded_amount'    => round((float)($ref[0]['total'] ?? 0), 2),
            'active_entitlements'=> (int)($ents[0]['cnt'] ?? 0),
            'subscriptions'      => $subBySt,
            'pending_withdrawals'=> (int)($wdPending[0]['cnt'] ?? 0),
            'pending_wd_amount'  => round((float)($wdPending[0]['total'] ?? 0), 2),
        ];
    }
}
