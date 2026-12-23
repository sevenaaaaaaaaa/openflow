<?php
declare(strict_types=1);
/**
 * 付费订阅系统（v2.1 商业化核心）
 *
 * 能力：计划管理 · 订阅生命周期 · 到期提醒 · 自动续费 · 取消流程
 * 存储：JSON 文件（subscription/plans.json + state.json + settings.json）
 * 依赖：PaymentChannel（支付）、会员系统（权益）、邮件发送
 */

function sub_plans_file(): string { return DATA_DIR . '/subscription/plans.json'; }
function sub_settings_file(): string { return DATA_DIR . '/subscription/settings.json'; }
function sub_state_file(): string { return DATA_DIR . '/subscription/state.json'; }

// ─── 订阅计划 ───
function sub_get_plans(): array { return json_read(sub_plans_file()); }
function sub_save_plans(array $plans): bool {
    if (!is_dir(dirname(sub_plans_file()))) mkdir(dirname(sub_plans_file()), 0755, true);
    return json_write(sub_plans_file(), $plans);
}
function sub_plan(string $planId): ?array {
    foreach (sub_get_plans() as $p) if (($p['id'] ?? '') === $planId) return $p;
    return null;
}
function sub_plans_enabled(): array {
    return array_values(array_filter(sub_get_plans(), fn($p) => !empty($p['enabled'])));
}

// ─── 订阅设置 ───
function sub_settings(): array {
    return array_merge([
        'enabled' => false,
        'currency' => 'CNY',
        // 到期提醒天数（在 expires_at 前几天提醒，逗号分隔）
        'reminder_days' => '7,3,1',
        // 自动续费尝试次数上限
        'max_renew_attempts' => 3,
        // Ghost 海外版
        'ghost_enabled' => false,
        'ghost_api_url' => '',
        'ghost_content_key' => '',
        'ghost_admin_key' => '',
    ], json_read(sub_settings_file()));
}
function sub_save_settings(array $s): bool {
    if (!is_dir(dirname(sub_settings_file()))) mkdir(dirname(sub_settings_file()), 0755, true);
    return json_write(sub_settings_file(), $s);
}

// ─── 订阅状态（统一真源：SQLite pf_subscriptions 优先，state.json 兼容镜像）───
function sub_unified_bridge_loaded(): bool {
    if (!class_exists('Database') || !defined('DATA_DIR')) return false;
    if (!function_exists('pf_sub_sync_from_legacy')) {
        $file = __DIR__ . '/PayFlowUnifiedSub.php';
        if (is_file($file)) require_once $file;
    }
    return function_exists('pf_sub_sync_from_legacy');
}

function sub_get_state(): array { return json_read(sub_state_file()); }
function sub_save_state(array $state): bool {
    if (!is_dir(dirname(sub_state_file()))) mkdir(dirname(sub_state_file()), 0755, true);
    return json_write(sub_state_file(), $state);
}
function sub_get_member(string $memberId): ?array {
    $state = sub_get_state();
    $legacy = $state[$memberId] ?? null;
    if (sub_unified_bridge_loaded()) {
        try {
            $pf = pf_sub_find_for_member($memberId);
            if ($pf) {
                $view = pf_sub_to_legacy_view($pf);
                return is_array($legacy) ? array_merge($legacy, $view) : $view;
            }
        } catch (\Throwable $e) {}
    }
    return is_array($legacy) ? $legacy : null;
}
function sub_set_member(string $memberId, array $info): void {
    if (sub_unified_bridge_loaded()) {
        try {
            $synced = pf_sub_sync_from_legacy($memberId, $info);
            if ($synced && !empty($synced['id'])) {
                $info['pf_subscription_id'] = (string)$synced['id'];
            }
        } catch (\Throwable $e) {}
    }
    $state = sub_get_state();
    $state[$memberId] = $info;
    sub_save_state($state);
}

// ─── 订阅生命周期 ───

/**
 * 创建订阅
 * @param string $memberId 会员ID
 * @param string $planId   计划ID
 * @param array  $opts     auto_renew, payment_method, order_id
 */
function sub_create(string $memberId, string $planId, array $opts = []): array {
    $plan = sub_plan($planId);
    if (!$plan) return ['ok' => false, 'error' => '计划不存在'];

    $now = date('Y-m-d H:i:s');
    $period = $plan['period'] ?? 'month';
    $expires = ($period === 'year')
        ? date('Y-m-d', strtotime('+1 year'))
        : date('Y-m-d', strtotime('+1 month'));

    $sub = [
        'plan_id'        => $planId,
        'status'         => 'active',
        'auto_renew'     => !empty($opts['auto_renew']),
        'created_at'     => $now,
        'expires_at'     => $expires,
        'renewed_at'     => $now,
        'cancel_at'      => '',          // 到期后才真正取消（提前取消不立即断）
        'cancel_reason'  => '',
        'payment_method' => $opts['payment_method'] ?? '',
        'order_id'       => $opts['order_id'] ?? '',
        'renew_attempts' => 0,
        'last_reminder'  => '',
        'history'        => [['ts' => $now, 'action' => 'created', 'plan' => $planId]],
    ];
    sub_set_member($memberId, $sub);
    // 同步会员等级
    if (function_exists('mem_sync_from_subscription')) mem_sync_from_subscription($memberId);
    // 触发事件（旁路）
    if (function_exists('plugin_hook')) plugin_hook('subscription_created', $sub);
    return ['ok' => true, 'subscription' => $sub];
}

// 当前会员是否有活跃订阅（兼容 active / pending_cancel / past_due / grace）
function sub_is_active(string $memberId): bool {
    $s = sub_get_member($memberId);
    if (!$s) return false;
    $status = $s['status'] ?? '';
    if (in_array($status, ['past_due', 'grace'], true)) {
        if ($status === 'grace' && !empty($s['grace_until']) && strtotime((string)$s['grace_until']) < time()) {
            return false;
        }
        return true;
    }
    if ($status !== 'active' && $status !== 'pending_cancel') return false;
    if (!empty($s['expires_at']) && $s['expires_at'] < date('Y-m-d')) return false;
    return true;
}

// ─── 取消订阅 ───

/**
 * 取消订阅（可选立即或到期后）
 * @param string $memberId
 * @param string $reason
 * @param bool   $immediate true=立即取消，false=到期后取消（默认）
 */
function sub_cancel(string $memberId, string $reason = '', bool $immediate = false): array {
    $s = sub_get_member($memberId);
    if (!$s) return ['ok' => false, 'error' => '无订阅'];
    if (($s['status'] ?? '') !== 'active') return ['ok' => false, 'error' => '订阅非活跃'];

    $now = date('Y-m-d H:i:s');
    if ($immediate) {
        $s['status'] = 'cancelled';
        $s['expires_at'] = date('Y-m-d');
    } else {
        $s['status'] = 'pending_cancel';
        $s['cancel_at'] = $s['expires_at'] ?? '';
    }
    $s['cancel_reason'] = $reason;
    $s['history'][] = ['ts' => $now, 'action' => 'cancelled', 'reason' => $reason, 'immediate' => $immediate];
    sub_set_member($memberId, $s);
    // 同步会员等级
    if (function_exists('mem_sync_from_subscription')) mem_sync_from_subscription($memberId);
    // 发送取消确认（旁路）
    if (function_exists('sub_send_cancellation_email')) sub_send_cancellation_email($memberId, $s, $immediate);
    if (function_exists('plugin_hook')) plugin_hook('subscription_cancelled', $s);
    return ['ok' => true, 'status' => $s['status']];
}

/**
 * 恢复已取消的订阅（仅 pending_cancel 状态可恢复）
 */
function sub_resume(string $memberId): array {
    $s = sub_get_member($memberId);
    if (!$s) return ['ok' => false, 'error' => '无订阅'];
    if (($s['status'] ?? '') !== 'pending_cancel') return ['ok' => false, 'error' => '订阅非待取消状态'];

    $s['status'] = 'active';
    $s['cancel_at'] = '';
    $s['cancel_reason'] = '';
    $s['history'][] = ['ts' => date('Y-m-d H:i:s'), 'action' => 'resumed'];
    sub_set_member($memberId, $s);
    // 同步会员等级
    if (function_exists('mem_sync_from_subscription')) mem_sync_from_subscription($memberId);
    return ['ok' => true];
}

// ─── 自动续费 ───

/**
 * 尝试续费（由 cron 调用）
 * @return array ['ok'=>bool, 'attempted'=>int, 'succeeded'=>int, 'failed'=>int]
 */
function sub_attempt_renewals(): array {
    // 消除双轨续费：启用 PayFlow 时由 FlowCron -> pf_subscription_process_due() 唯一负责到期续费与重试
    if (sub_unified_bridge_loaded() && class_exists('PluginSystem') && PluginSystem::is_enabled('payflow-commerce')) {
        return ['ok' => true, 'attempted' => 0, 'succeeded' => 0, 'failed' => 0, 'delegated' => 'payflow'];
    }
    $settings = sub_settings();
    $maxAttempts = (int)($settings['max_renew_attempts'] ?? 3);
    $state = sub_get_state();
    $today = date('Y-m-d');
    $attempted = 0; $succeeded = 0; $failed = 0;

    foreach ($state as $mid => &$s) {
        // 只处理 active + auto_renew + 即将到期（3天内）的订阅
        if (($s['status'] ?? '') !== 'active') continue;
        if (empty($s['auto_renew'])) continue;
        $expires = $s['expires_at'] ?? '';
        if ($expires === '' || $expires > date('Y-m-d', strtotime('+3 days'))) continue;
        if ($expires < $today) continue; // 已过期，交给 expire_check 处理

        $attempts = (int)($s['renew_attempts'] ?? 0);
        if ($attempts >= $maxAttempts) continue; // 已达最大尝试次数

        if (($s['pending_renewal_for'] ?? '') === $expires) continue;
        $renewResult = sub_try_renew_payment($mid, $s);
        if (!empty($renewResult['unavailable'])) continue;
        $attempted++;
        // 普通收银台只能创建待支付订单。由 shop_mark_paid 收到支付确认后延长权益。
        if (!empty($renewResult['pending'])) {
            $s['pending_renewal_for'] = $expires;
            $s['history'][] = ['ts' => date('Y-m-d H:i:s'), 'action' => 'renewal_pending', 'order_id' => $renewResult['order_id']];
            continue;
        }
        $s['renew_attempts'] = $attempts + 1;
        $failed++;
        $s['history'][] = ['ts' => date('Y-m-d H:i:s'), 'action' => 'renew_failed', 'reason' => $renewResult['error']];
    }
    unset($s);
    if ($attempted) sub_save_state($state);
    return ['ok' => true, 'attempted' => $attempted, 'succeeded' => $succeeded, 'failed' => $failed];
}

/**
 * 执行续费支付（调用支付通道）
 */
function sub_try_renew_payment(string $memberId, array $sub): array {
    $plan = sub_plan($sub['plan_id'] ?? '');
    if (!$plan) return ['ok' => false, 'error' => '计划不存在'];
    $amount = (float)($plan['price'] ?? 0);
    if ($amount <= 0) return ['ok' => false, 'error' => '价格异常'];

    // 使用上次支付方式（或默认通道）
    $method = $sub['payment_method'] ?? '';
    if (empty($method) || !function_exists('payment_channel_ready') || !payment_channel_ready($method)
        || !function_exists('payment_channel_create') || !function_exists('shop_orders_file')) {
        return ['ok' => false, 'unavailable' => true, 'error' => '支付通道不可用'];
    }

    // 创建订单
    $orderId = 'sub_' . $memberId . '_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
    $order = [
        'id'          => $orderId,
        'member_id'   => $memberId,
        'type'        => 'subscription',
        'plan_id'     => $sub['plan_id'],
        'period'      => $plan['period'] ?? 'month',
        'auto_renew'  => true,
        'course_title' => '续费：' . $plan['name'],
        'amount'      => $amount,
        'currency'    => sub_settings()['currency'] ?? 'CNY',
        'status'      => 'pending',
        'payment_method' => $method,
        'created_at'  => date('Y-m-d H:i:s'),
    ];
    if (!json_update(shop_orders_file(), static fn(array $orders) => [...$orders, $order])['ok']) {
        return ['ok' => false, 'unavailable' => true, 'error' => '续费订单保存失败'];
    }

    $result = payment_channel_create($method, $order);
    if (!empty($result['ok']) && (!empty($result['pay_url']) || !empty($result['qrcode']))) {
        return ['ok' => false, 'pending' => true, 'order_id' => $orderId];
    }
    return ['ok' => false, 'error' => '支付创建失败'];
}

// ─── 到期提醒 ───

/**
 * 发送到期提醒（由 cron 调用）
 * @return array ['ok'=>bool, 'sent'=>int]
 */
function sub_send_reminders(): array {
    $settings = sub_settings();
    $reminderDays = array_map('intval', explode(',', $settings['reminder_days'] ?? '7,3,1'));
    $state = sub_get_state();
    $today = date('Y-m-d');
    $sent = 0;

    foreach ($state as $mid => $s) {
        if (($s['status'] ?? '') !== 'active' && ($s['status'] ?? '') !== 'pending_cancel') continue;
        $expires = $s['expires_at'] ?? '';
        if ($expires === '' || $expires < $today) continue;

        $daysLeft = (int)floor((strtotime($expires) - strtotime($today)) / 86400);
        $lastReminder = $s['last_reminder'] ?? '';

        foreach ($reminderDays as $day) {
            if ($daysLeft === $day && $lastReminder !== $today) {
                // 发送提醒（旁路，失败不影响主逻辑）
                if (function_exists('sub_send_expiry_reminder')) {
                    sub_send_expiry_reminder($mid, $s, $daysLeft);
                }
                $state[$mid]['last_reminder'] = $today;
                $state[$mid]['history'][] = ['ts' => date('Y-m-d H:i:s'), 'action' => 'reminder_sent', 'days_left' => $daysLeft];
                $sent++;
                break; // 每天最多提醒一次
            }
        }
    }
    sub_save_state($state);
    return ['ok' => true, 'sent' => $sent];
}

// ─── 检查所有订阅是否过期（cron 调用，扩展现有逻辑）───
function sub_expire_check(): void {
    $state = sub_get_state();
    $changed = false;
    $changedMembers = [];
    foreach ($state as $mid => &$s) {
        if (($s['status'] ?? '') === 'active' && !empty($s['expires_at']) && $s['expires_at'] < date('Y-m-d')) {
            $s['status'] = 'expired';
            $s['history'][] = ['ts' => date('Y-m-d H:i:s'), 'action' => 'expired'];
            $changed = true;
            $changedMembers[] = $mid;
            // 到期事件（旁路）
            if (function_exists('plugin_hook')) plugin_hook('subscription_expired', $s);
        }
        // pending_cancel 且已过到期日 → 正式取消
        if (($s['status'] ?? '') === 'pending_cancel' && !empty($s['cancel_at']) && $s['cancel_at'] < date('Y-m-d')) {
            $s['status'] = 'cancelled';
            $s['history'][] = ['ts' => date('Y-m-d H:i:s'), 'action' => 'cancelled_by_expiry'];
            $changed = true;
            $changedMembers[] = $mid;
        }
    }
    unset($s);
    if ($changed) {
        sub_save_state($state);
        if (sub_unified_bridge_loaded()) {
            foreach ($changedMembers as $mid) {
                try {
                    if (isset($state[$mid])) pf_sub_sync_from_legacy((string)$mid, $state[$mid]);
                } catch (\Throwable $e) {}
            }
        }
        // 同步会员等级
        foreach ($changedMembers as $mid) {
            if (function_exists('mem_sync_from_subscription')) mem_sync_from_subscription($mid);
        }
    }
}

// ─── 查询 / 统计 ───

function sub_stats(): array {
    $state = sub_get_state();
    $stats = ['active' => 0, 'pending_cancel' => 0, 'expired' => 0, 'cancelled' => 0, 'total' => 0];
    if (sub_unified_bridge_loaded()) {
        try {
            $u = pf_sub_unified_stats();
            if (($u['total'] ?? 0) > 0) {
                $stats['active'] = (int)$u['active'] + (int)$u['past_due'] + (int)$u['grace'];
                $stats['pending_cancel'] = (int)$u['pending_cancel'];
                $stats['expired'] = (int)$u['expired'] + (int)$u['downgraded'];
                $stats['cancelled'] = (int)$u['cancelled'];
                $stats['past_due'] = (int)$u['past_due'];
                $stats['grace'] = (int)$u['grace'];
                $stats['mandate_active'] = (int)$u['mandate_active'];
                $stats['total'] = (int)$u['total'];
                return $stats;
            }
        } catch (\Throwable $e) {}
    }
    foreach ($state as $s) {
        $st = $s['status'] ?? 'unknown';
        $stats[$st] = ($stats[$st] ?? 0) + 1;
        $stats['total']++;
    }
    return $stats;
}

function sub_list_by_status(string $status): array {
    $out = [];
    foreach (sub_get_state() as $mid => $s) {
        if (($s['status'] ?? '') === $status) $out[$mid] = $s;
    }
    return $out;
}

// ─── Ghost 海外版支持（保留原有逻辑）───
function sub_ghost_enabled(): bool {
    $s = sub_settings();
    return !empty($s['ghost_enabled']) && !empty($s['ghost_api_url']);
}
function sub_ghost_content_key(): string {
    return sub_settings()['ghost_content_key'] ?? '';
}
