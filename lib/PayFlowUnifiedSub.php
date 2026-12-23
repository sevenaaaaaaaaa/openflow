<?php
declare(strict_types=1);
/**
 * PayFlowUnifiedSub —— 统一订阅真源与旧订阅平滑收编（Batch 4）
 *
 * 目标：消除 SubscriptionSystem（data/subscription/state.json）与 PayFlow（SQLite pf_subscriptions）双轨运行。
 * 原则：
 *   1. SQLite pf_subscriptions 为唯一订阅真源，支持 member_id / email 双索引查询；
 *   2. data/subscription/state.json 保留为兼容镜像，历史存量可通过 pf_sub_migrate_legacy() 幂等迁移；
 *   3. 旧入口（sub_create / sub_cancel / sub_resume / sub_set_member / sub_expire_check）在 SQLite 可用时自动写入统一真源；
 *   4. PayFlow 侧创建的订阅（含支付宝周期签约）反向对 sub_get_member() / sub_is_active() / 会员中心可见；
 *   5. 续费心跳统一收敛至 pf_subscription_process_due()，不再与旧 sub_attempt_renewals() 双轨并发出单。
 */

require_once __DIR__ . '/PayFlowCommerce.php';

if (!function_exists('pf_sub_unified_ready')) {

    function pf_sub_unified_ready(): bool {
        return class_exists('Database') && defined('DATA_DIR');
    }

    /**
     * 解析会员邮箱（memberLookup -> member_get -> SQLite members -> members/index.json -> member:<id> 兜底）
     */
    function pf_sub_resolve_email(string $memberId, ?callable $memberLookup = null): string {
        $memberId = trim($memberId);
        if ($memberId === '') return '';
        if (filter_var($memberId, FILTER_VALIDATE_EMAIL)) {
            return strtolower($memberId);
        }
        if ($memberLookup !== null) {
            $m = $memberLookup($memberId);
            if (is_array($m) && !empty($m['email'])) return strtolower(trim((string)$m['email']));
            if (is_string($m) && trim($m) !== '') return strtolower(trim($m));
        }
        if (function_exists('member_get')) {
            try {
                $m = member_get($memberId);
                if (is_array($m) && !empty($m['email'])) return strtolower(trim((string)$m['email']));
            } catch (\Throwable $e) {}
        }
        if (class_exists('Database')) {
            try {
                $rows = Database::query("SELECT email FROM members WHERE id = ? LIMIT 1", [$memberId]);
                if (!empty($rows[0]['email'])) return strtolower(trim((string)$rows[0]['email']));
            } catch (\Throwable $e) {}
        }
        if (defined('DATA_DIR') && function_exists('json_read')) {
            $idx = DATA_DIR . '/members/index.json';
            if (is_file($idx)) {
                foreach ((array)json_read($idx) as $m) {
                    if (is_array($m) && (string)($m['id'] ?? '') === $memberId && !empty($m['email'])) {
                        return strtolower(trim((string)$m['email']));
                    }
                }
            }
        }
        return 'member:' . strtolower($memberId);
    }

    function pf_sub_map_channel(string $method): string {
        $m = strtolower(trim($method));
        return match ($m) {
            'alipay', 'alipay_rsa2' => 'alipay_rsa2',
            'wechat', 'wechat_v3', 'wxpay' => 'wechat_v3',
            'crypto', 'usdt' => 'crypto',
            default => 'manual',
        };
    }

    function pf_sub_date_to_iso(string $dateStr): string {
        $dateStr = trim($dateStr);
        if ($dateStr === '') return '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
            return $dateStr . 'T23:59:59Z';
        }
        $ts = strtotime($dateStr);
        return $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : $dateStr;
    }

    function pf_sub_iso_to_date(string $iso): string {
        $iso = trim($iso);
        if ($iso === '') return '';
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $iso, $m)) return $m[1];
        $ts = strtotime($iso);
        return $ts ? date('Y-m-d', $ts) : $iso;
    }

    /**
     * 将单条旧订阅记录（SubscriptionSystem state.json）同步写入 pf_subscriptions 真源
     *
     * @param array<string,mixed> $legacy
     * @return array<string,mixed>|null
     */
    function pf_sub_sync_from_legacy(string $memberId, array $legacy, ?string $email = null): ?array {
        if (!pf_sub_unified_ready()) return null;
        pf_commerce_ensure();

        $memberId = trim($memberId);
        if ($memberId === '') return null;
        $resolvedEmail = $email !== null && trim($email) !== ''
            ? strtolower(trim($email))
            : pf_sub_resolve_email($memberId);

        $planId = trim((string)($legacy['plan_id'] ?? '')) ?: 'subscription';
        $plan = function_exists('sub_plan') ? sub_plan($planId) : null;
        $period = (string)($plan['period'] ?? 'month');
        $planDays = $period === 'year' ? 365 : 30;
        $amount = max(0.0, round((float)($plan['price'] ?? 0), 2));
        $channel = pf_sub_map_channel((string)($legacy['payment_method'] ?? 'manual'));

        $existingId = trim((string)($legacy['pf_subscription_id'] ?? ''));
        if ($existingId === '') {
            $found = Database::query(
                "SELECT id FROM pf_subscriptions WHERE member_id = ? ORDER BY updated_at DESC LIMIT 1",
                [$memberId]
            );
            $existingId = (string)($found[0]['id'] ?? '');
        }
        $subId = $existingId !== '' ? $existingId : ('sub_leg_' . substr(hash('sha256', $memberId), 0, 12));

        $status = (string)($legacy['status'] ?? 'active');
        if (!in_array($status, ['active', 'past_due', 'grace', 'pending_cancel', 'downgraded', 'expired', 'cancelled'], true)) {
            $status = 'active';
        }
        $periodEnd = pf_sub_date_to_iso((string)($legacy['expires_at'] ?? ''));
        if ($periodEnd === '') $periodEnd = gmdate('Y-m-d\TH:i:s\Z', time() + $planDays * 86400);
        $cancelAt = pf_sub_date_to_iso((string)($legacy['cancel_at'] ?? ''));
        $cancelReason = (string)($legacy['cancel_reason'] ?? '');
        $lastReminder = (string)($legacy['last_reminder'] ?? '');
        $autoRenew = !empty($legacy['auto_renew']) ? 1 : 0;
        $retryCount = max(0, (int)($legacy['renew_attempts'] ?? 0));
        $createdAt = pf_sub_date_to_iso((string)($legacy['created_at'] ?? '')) ?: gmdate('Y-m-d\TH:i:s\Z');
        $updatedAt = gmdate('Y-m-d\TH:i:s\Z');

        $prev = Database::query("SELECT * FROM pf_subscriptions WHERE id = ? LIMIT 1", [$subId])[0] ?? null;
        $source = $prev ? (string)($prev['source'] ?? 'payflow') : 'legacy_migrated';
        $nextRetry = $prev ? (string)($prev['next_retry_at'] ?? '') : '';
        $graceUntil = $prev ? (string)($prev['grace_until'] ?? '') : '';

        Database::execute(
            "INSERT OR REPLACE INTO pf_subscriptions
             (id, email, product_slug, plan_days, amount, channel, status, current_period_end, retry_count, next_retry_at, grace_until, member_id, plan_id, auto_renew, cancel_at, cancel_reason, last_reminder, source, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $subId, $resolvedEmail, $planId, $planDays, $amount, $channel, $status,
                $periodEnd, $retryCount, $nextRetry, $graceUntil,
                $memberId, $planId, $autoRenew, $cancelAt, $cancelReason, $lastReminder,
                $source, $prev ? (string)$prev['created_at'] : $createdAt, $updatedAt,
            ]
        );

        $isEntActive = in_array($status, ['active', 'pending_cancel', 'past_due', 'grace'], true)
            && (strtotime($periodEnd) === false || strtotime($periodEnd) >= time());
        pf_entitlement_put([
            'email'      => $resolvedEmail,
            'active'     => $isEntActive,
            'level'      => $isEntActive ? ($planId !== '' ? $planId : 'pro') : 'free',
            'product'    => $planId,
            'order_no'   => $subId,
            'last_event' => 'subscription.synced',
            'expires_at' => $isEntActive ? $periodEnd : '',
            'updated_at' => $updatedAt,
        ]);

        return Database::query("SELECT * FROM pf_subscriptions WHERE id = ? LIMIT 1", [$subId])[0] ?? null;
    }

    /**
     * 将 pf_subscriptions 状态回写至兼容镜像 data/subscription/state.json（仅当关联了 member_id）
     */
    function pf_sub_mirror_to_legacy(string $subId): void {
        if (!pf_sub_unified_ready() || !function_exists('sub_get_state') || !function_exists('sub_save_state')) return;
        pf_commerce_ensure();
        $row = Database::query("SELECT * FROM pf_subscriptions WHERE id = ? LIMIT 1", [$subId])[0] ?? null;
        if (!$row) return;
        $memberId = trim((string)($row['member_id'] ?? ''));
        if ($memberId === '') return;

        $state = sub_get_state();
        $prev = is_array($state[$memberId] ?? null) ? $state[$memberId] : [];
        $state[$memberId] = array_merge($prev, pf_sub_to_legacy_view($row));
        sub_save_state($state);
        if (function_exists('mem_sync_from_subscription')) {
            try { mem_sync_from_subscription($memberId); } catch (\Throwable $e) {}
        }
    }

    /**
     * 将 pf_subscriptions 行映射为旧 SubscriptionSystem 兼容视图
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    function pf_sub_to_legacy_view(array $row): array {
        $status = (string)($row['status'] ?? 'active');
        $mappedStatus = $status === 'downgraded' ? 'expired' : $status;
        return [
            'pf_subscription_id' => (string)($row['id'] ?? ''),
            'member_id'          => (string)($row['member_id'] ?? ''),
            'email'              => (string)($row['email'] ?? ''),
            'plan_id'            => (string)(($row['plan_id'] ?? '') ?: ($row['product_slug'] ?? '')),
            'product_slug'       => (string)($row['product_slug'] ?? ''),
            'status'             => $mappedStatus,
            'pf_status'          => $status,
            'auto_renew'         => !empty($row['auto_renew']),
            'expires_at'         => pf_sub_iso_to_date((string)($row['current_period_end'] ?? '')),
            'current_period_end' => (string)($row['current_period_end'] ?? ''),
            'cancel_at'          => pf_sub_iso_to_date((string)($row['cancel_at'] ?? '')),
            'cancel_reason'      => (string)($row['cancel_reason'] ?? ''),
            'payment_method'     => (string)($row['channel'] ?? 'manual'),
            'renew_attempts'     => (int)($row['retry_count'] ?? 0),
            'next_retry_at'      => (string)($row['next_retry_at'] ?? ''),
            'grace_until'        => (string)($row['grace_until'] ?? ''),
            'last_reminder'      => (string)($row['last_reminder'] ?? ''),
            'source'             => (string)($row['source'] ?? 'payflow'),
            'created_at'         => (string)($row['created_at'] ?? ''),
            'updated_at'         => (string)($row['updated_at'] ?? ''),
        ];
    }

    /**
     * 按 member_id 或 email 查询该会员在统一真源 pf_subscriptions 中的主订阅
     *
     * @return array<string,mixed>|null
     */
    function pf_sub_find_for_member(string $memberId, string $email = ''): ?array {
        if (!pf_sub_unified_ready()) return null;
        pf_commerce_ensure();
        $memberId = trim($memberId);
        $email = strtolower(trim($email));
        if ($email === '' && $memberId !== '') {
            $resolved = pf_sub_resolve_email($memberId);
            if ($resolved !== '' && !str_starts_with($resolved, 'member:')) {
                $email = $resolved;
            }
        }
        $orderSql = "CASE status WHEN 'active' THEN 1 WHEN 'pending_cancel' THEN 2 WHEN 'past_due' THEN 3 WHEN 'grace' THEN 4 ELSE 9 END, updated_at DESC";
        if ($memberId !== '' && $email !== '') {
            $rows = Database::query(
                "SELECT * FROM pf_subscriptions WHERE member_id = ? OR LOWER(email) = ? ORDER BY {$orderSql} LIMIT 1",
                [$memberId, $email]
            );
            return $rows[0] ?? null;
        }
        if ($memberId !== '') {
            $rows = Database::query(
                "SELECT * FROM pf_subscriptions WHERE member_id = ? ORDER BY {$orderSql} LIMIT 1",
                [$memberId]
            );
            return $rows[0] ?? null;
        }
        if ($email !== '') {
            $rows = Database::query(
                "SELECT * FROM pf_subscriptions WHERE LOWER(email) = ? ORDER BY {$orderSql} LIMIT 1",
                [$email]
            );
            return $rows[0] ?? null;
        }
        return null;
    }

    /**
     * 幂等迁移 data/subscription/state.json 全部存量旧订阅到 pf_subscriptions
     *
     * @return array<string,mixed>
     */
    function pf_sub_migrate_legacy(?callable $memberLookup = null): array {
        if (!pf_sub_unified_ready()) {
            return ['ok' => false, 'error' => 'database_unavailable'];
        }
        pf_commerce_ensure();
        $stateFile = function_exists('sub_state_file') ? sub_state_file() : (DATA_DIR . '/subscription/state.json');
        $state = (is_file($stateFile) && function_exists('json_read')) ? (array)json_read($stateFile) : [];
        if (!$state) {
            return ['ok' => true, 'total' => 0, 'migrated' => 0, 'updated' => 0, 'already_synced' => 0, 'items' => []];
        }

        $migrated = 0;
        $updated = 0;
        $alreadySynced = 0;
        $items = [];
        $stateDirty = false;

        foreach ($state as $memberId => $legacy) {
            if (!is_array($legacy)) continue;
            $mid = (string)$memberId;
            $email = pf_sub_resolve_email($mid, $memberLookup);
            $expectedId = trim((string)($legacy['pf_subscription_id'] ?? '')) ?: ('sub_leg_' . substr(hash('sha256', $mid), 0, 12));
            $existing = Database::query("SELECT * FROM pf_subscriptions WHERE id = ? OR member_id = ? LIMIT 1", [$expectedId, $mid])[0] ?? null;

            $legStatus = (string)($legacy['status'] ?? 'active');
            $legExpDate = pf_sub_iso_to_date((string)($legacy['expires_at'] ?? ''));
            $legPlan = trim((string)($legacy['plan_id'] ?? '')) ?: 'subscription';

            if ($existing) {
                $pfStatus = (string)$existing['status'];
                $pfStatusNorm = $pfStatus === 'downgraded' ? 'expired' : $pfStatus;
                $pfExpDate = pf_sub_iso_to_date((string)$existing['current_period_end']);
                $pfPlan = (string)(($existing['plan_id'] ?? '') ?: $existing['product_slug']);
                $inSync = ($pfStatusNorm === $legStatus && $pfExpDate === $legExpDate && $pfPlan === $legPlan && (string)$existing['member_id'] === $mid);
                if ($inSync) {
                    if (empty($legacy['pf_subscription_id'])) {
                        $state[$mid]['pf_subscription_id'] = (string)$existing['id'];
                        $stateDirty = true;
                    }
                    $alreadySynced++;
                    $items[] = ['member_id' => $mid, 'subscription_id' => (string)$existing['id'], 'action' => 'already_synced'];
                    continue;
                }
                $synced = pf_sub_sync_from_legacy($mid, array_merge($legacy, ['pf_subscription_id' => (string)$existing['id']]), $email);
                if ($synced) {
                    $state[$mid]['pf_subscription_id'] = (string)$synced['id'];
                    $stateDirty = true;
                    $updated++;
                    $items[] = ['member_id' => $mid, 'subscription_id' => (string)$synced['id'], 'action' => 'updated'];
                }
            } else {
                $synced = pf_sub_sync_from_legacy($mid, $legacy, $email);
                if ($synced) {
                    $state[$mid]['pf_subscription_id'] = (string)$synced['id'];
                    $stateDirty = true;
                    $migrated++;
                    $items[] = ['member_id' => $mid, 'subscription_id' => (string)$synced['id'], 'action' => 'migrated'];
                }
            }
        }

        if ($stateDirty && function_exists('sub_save_state')) {
            sub_save_state($state);
        } elseif ($stateDirty && function_exists('json_write')) {
            @mkdir(dirname($stateFile), 0755, true);
            json_write($stateFile, $state);
        }

        return [
            'ok'             => true,
            'total'          => count($state),
            'migrated'       => $migrated,
            'updated'        => $updated,
            'already_synced' => $alreadySynced,
            'items'          => $items,
        ];
    }

    /**
     * 检查旧订阅 JSON 与 pf_subscriptions 之间的未迁移/漂移条数（供上线验收工具和后台提示）
     *
     * @return array{total_legacy:int,unmigrated:int,drifted:int,synced:int,details:list<array<string,string>>}
     */
    function pf_sub_legacy_drift(): array {
        $empty = ['total_legacy' => 0, 'unmigrated' => 0, 'drifted' => 0, 'synced' => 0, 'details' => []];
        if (!pf_sub_unified_ready()) return $empty;
        pf_commerce_ensure();
        $stateFile = function_exists('sub_state_file') ? sub_state_file() : (DATA_DIR . '/subscription/state.json');
        $state = (is_file($stateFile) && function_exists('json_read')) ? (array)json_read($stateFile) : [];
        if (!$state) return $empty;

        $unmigrated = 0;
        $drifted = 0;
        $synced = 0;
        $details = [];
        foreach ($state as $mid => $legacy) {
            if (!is_array($legacy)) continue;
            $mid = (string)$mid;
            $sid = trim((string)($legacy['pf_subscription_id'] ?? ''));
            $row = $sid !== ''
                ? (Database::query("SELECT * FROM pf_subscriptions WHERE id = ? LIMIT 1", [$sid])[0] ?? null)
                : (Database::query("SELECT * FROM pf_subscriptions WHERE member_id = ? ORDER BY updated_at DESC LIMIT 1", [$mid])[0] ?? null);
            if (!$row) {
                $unmigrated++;
                $details[] = ['member_id' => $mid, 'issue' => 'unmigrated'];
                continue;
            }
            $legStatus = (string)($legacy['status'] ?? 'active');
            $pfStatus = (string)$row['status'];
            $pfNorm = $pfStatus === 'downgraded' ? 'expired' : $pfStatus;
            $legExp = pf_sub_iso_to_date((string)($legacy['expires_at'] ?? ''));
            $pfExp = pf_sub_iso_to_date((string)$row['current_period_end']);
            if ($pfNorm !== $legStatus || ($legExp !== '' && $pfExp !== $legExp)) {
                $drifted++;
                $details[] = ['member_id' => $mid, 'subscription_id' => (string)$row['id'], 'issue' => "status/expiry drift (legacy={$legStatus}@{$legExp}, pf={$pfStatus}@{$pfExp})"];
            } else {
                $synced++;
            }
        }
        return [
            'total_legacy' => count($state),
            'unmigrated'   => $unmigrated,
            'drifted'      => $drifted,
            'synced'       => $synced,
            'details'      => $details,
        ];
    }

    /**
     * 取消统一订阅（默认到期后取消 pending_cancel；$immediate=true 立即终止并回收权益）
     *
     * @return array<string,mixed>
     */
    function pf_sub_cancel(string $subId, string $reason = '', bool $immediate = false, ?int $nowTs = null): array {
        if (!pf_sub_unified_ready()) return ['ok' => false, 'error' => 'database_unavailable'];
        pf_commerce_ensure();
        $row = Database::query("SELECT * FROM pf_subscriptions WHERE id = ? LIMIT 1", [$subId])[0] ?? null;
        if (!$row) return ['ok' => false, 'error' => 'subscription_not_found'];
        if (!in_array((string)$row['status'], ['active', 'past_due', 'grace'], true)) {
            return ['ok' => false, 'error' => 'subscription_not_active'];
        }

        $now = $nowTs ?? time();
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $now);
        $newStatus = $immediate ? 'cancelled' : 'pending_cancel';
        $cancelAt = $immediate ? $nowIso : (string)$row['current_period_end'];

        txn_run(static function () use ($subId, $row, $newStatus, $cancelAt, $reason, $immediate, $nowIso) {
            Database::execute(
                "UPDATE pf_subscriptions SET status = ?, auto_renew = 0, cancel_at = ?, cancel_reason = ?, updated_at = ? WHERE id = ?",
                [$newStatus, $cancelAt, $reason, $nowIso, $subId]
            );
            if ($immediate) {
                Database::execute(
                    "UPDATE pf_entitlements SET active = 0, level = 'free', last_event = 'subscription.canceled', expires_at = '', updated_at = ?
                     WHERE email = ? AND (order_no = ? OR product = ?)",
                    [$nowIso, (string)$row['email'], $subId, (string)$row['product_slug']]
                );
            }
        });

        pf_sub_mirror_to_legacy($subId);
        if (class_exists('EventBus')) {
            EventBus::publish('commerce.subscription.updated', [
                'subscription_id' => $subId,
                'email'           => (string)$row['email'],
                'product'         => (string)$row['product_slug'],
                'status'          => $newStatus,
                'reason'          => $reason,
                'immediate'       => $immediate,
                'raw_type'        => 'subscription.canceled',
            ], 'plugin:payflow-commerce', 'pf_sub_cancel_req:' . $subId . ':' . $now);
        }

        $fresh = Database::query("SELECT * FROM pf_subscriptions WHERE id = ? LIMIT 1", [$subId])[0] ?? $row;
        return ['ok' => true, 'status' => $newStatus, 'subscription' => $fresh];
    }

    /**
     * 恢复待取消订阅（pending_cancel → active）
     *
     * @return array<string,mixed>
     */
    function pf_sub_resume(string $subId, ?int $nowTs = null): array {
        if (!pf_sub_unified_ready()) return ['ok' => false, 'error' => 'database_unavailable'];
        pf_commerce_ensure();
        $row = Database::query("SELECT * FROM pf_subscriptions WHERE id = ? LIMIT 1", [$subId])[0] ?? null;
        if (!$row) return ['ok' => false, 'error' => 'subscription_not_found'];
        if ((string)$row['status'] !== 'pending_cancel') {
            return ['ok' => false, 'error' => 'subscription_not_pending_cancel'];
        }
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs ?? time());
        Database::execute(
            "UPDATE pf_subscriptions SET status = 'active', cancel_at = '', cancel_reason = '', updated_at = ? WHERE id = ?",
            [$nowIso, $subId]
        );
        pf_sub_mirror_to_legacy($subId);
        $fresh = Database::query("SELECT * FROM pf_subscriptions WHERE id = ? LIMIT 1", [$subId])[0] ?? $row;
        return ['ok' => true, 'status' => 'active', 'subscription' => $fresh];
    }

    /**
     * 后台人工续期（统一写入 pf_subscriptions 并同步权益与兼容镜像）
     *
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    function pf_sub_extend(string $subId, int $months = 1, array $opts = []): array {
        if (!pf_sub_unified_ready()) return ['ok' => false, 'error' => 'database_unavailable'];
        pf_commerce_ensure();
        $months = max(1, min(60, $months));
        $row = Database::query("SELECT * FROM pf_subscriptions WHERE id = ? OR member_id = ? ORDER BY updated_at DESC LIMIT 1", [$subId, $subId])[0] ?? null;
        $now = time();
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $now);

        if (!$row) {
            $memberId = trim((string)($opts['member_id'] ?? $subId));
            $planId = trim((string)($opts['plan_id'] ?? 'pro')) ?: 'pro';
            $email = pf_sub_resolve_email($memberId);
            $newEnd = gmdate('Y-m-d\TH:i:s\Z', strtotime("+{$months} month", $now));
            $created = pf_subscription_create([
                'member_id'          => $memberId,
                'email'              => $email,
                'product_slug'       => $planId,
                'plan_id'            => $planId,
                'plan_days'          => $months * 30,
                'amount'             => (float)($opts['amount'] ?? 0),
                'channel'            => 'manual',
                'auto_renew'         => !empty($opts['auto_renew']),
                'current_period_end' => $newEnd,
                'source'             => 'admin_extend',
            ], $now);
            if (!empty($created['subscription']['id'])) {
                pf_sub_mirror_to_legacy((string)$created['subscription']['id']);
            }
            return $created;
        }

        $baseTs = (!empty($row['current_period_end']) && strtotime((string)$row['current_period_end']) > $now)
            ? (int)strtotime((string)$row['current_period_end'])
            : $now;
        $newEnd = gmdate('Y-m-d\TH:i:s\Z', strtotime("+{$months} month", $baseTs));
        txn_run(static function () use ($row, $newEnd, $nowIso) {
            Database::execute(
                "UPDATE pf_subscriptions SET status = 'active', current_period_end = ?, retry_count = 0, next_retry_at = '', grace_until = '', cancel_at = '', updated_at = ? WHERE id = ?",
                [$newEnd, $nowIso, (string)$row['id']]
            );
            pf_entitlement_put([
                'email'      => (string)$row['email'],
                'active'     => true,
                'level'      => (string)(($row['plan_id'] ?? '') ?: 'pro'),
                'product'    => (string)$row['product_slug'],
                'order_no'   => (string)$row['id'],
                'last_event' => 'subscription.extended',
                'expires_at' => $newEnd,
                'updated_at' => $nowIso,
            ]);
        });
        pf_sub_mirror_to_legacy((string)$row['id']);
        $fresh = Database::query("SELECT * FROM pf_subscriptions WHERE id = ? LIMIT 1", [(string)$row['id']])[0] ?? $row;
        return ['ok' => true, 'subscription' => $fresh];
    }

    /**
     * 统一订阅列表（关联支付宝签约态）
     *
     * @param array<string,mixed> $filters
     * @return list<array<string,mixed>>
     */
    function pf_sub_unified_list(array $filters = []): array {
        if (!pf_sub_unified_ready()) return [];
        pf_commerce_ensure();
        $sql = "SELECT s.*, m.state AS mandate_state, m.agreement_no
                FROM pf_subscriptions s
                LEFT JOIN pf_mandates m ON s.id = m.subscription_id
                WHERE 1=1";
        $params = [];
        if (!empty($filters['status'])) {
            $sql .= " AND s.status = ?";
            $params[] = (string)$filters['status'];
        }
        if (!empty($filters['q'])) {
            $q = '%' . trim((string)$filters['q']) . '%';
            $sql .= " AND (s.id LIKE ? OR s.email LIKE ? OR s.member_id LIKE ? OR s.product_slug LIKE ?)";
            array_push($params, $q, $q, $q, $q);
        }
        $limit = max(1, min(500, (int)($filters['limit'] ?? 200)));
        $sql .= " ORDER BY s.updated_at DESC LIMIT {$limit}";
        return Database::query($sql, $params);
    }

    /**
     * 统一订阅状态统计
     *
     * @return array<string,int>
     */
    function pf_sub_unified_stats(): array {
        $stats = [
            'active' => 0, 'past_due' => 0, 'grace' => 0, 'pending_cancel' => 0,
            'downgraded' => 0, 'expired' => 0, 'cancelled' => 0, 'mandate_active' => 0, 'total' => 0,
        ];
        if (!pf_sub_unified_ready()) return $stats;
        pf_commerce_ensure();
        foreach (Database::query("SELECT status, COUNT(*) AS cnt FROM pf_subscriptions GROUP BY status") as $r) {
            $st = (string)$r['status'];
            $cnt = (int)$r['cnt'];
            $stats[$st] = ($stats[$st] ?? 0) + $cnt;
            $stats['total'] += $cnt;
        }
        $m = Database::query("SELECT COUNT(*) AS cnt FROM pf_mandates WHERE state = 'active'");
        $stats['mandate_active'] = (int)($m[0]['cnt'] ?? 0);
        return $stats;
    }
}
