<?php
declare(strict_types=1);
/**
 * IngestAdapters —— 第三方与 UserLoop 原报文数据源接入（P1-2 / Batch 1 扩展）
 *
 * 支持格式：
 *   - segment   Segment /v1/batch
 *   - ga4       Google Analytics 4 Measurement Protocol
 *   - sensors   神策 sensorsdata
 *   - userloop  UserLoop 原生监测事件（单条 / 批量 / MySQL-SQLite 导出行）
 *   - shopify   Shopify Webhook（orders / checkouts / customers / refunds）
 *   - hubspot   HubSpot Webhook（批量数组 / 单事件 / Contact 对象）
 *
 * 管线：格式识别 → 原报文只读归档（RawEventArchive）→ 归一化 → 幂等落 CDP（CdpSystem::track + CdpIdentityStore）。
 */

if (!function_exists('ingest_detect_format')) {

/** 识别数据源格式（仅看顶层键，零成本） */
function ingest_detect_format(array $p): string {
    if (isset($p['batch']) && is_array($p['batch']) && isset($p['batch'][0]['type'])) return 'segment';
    if (isset($p['events']) && is_array($p['events']) && isset($p['client_id'])) return 'ga4';
    if ((isset($p['distinct_id']) || isset($p['anonymous_id']))
        && isset($p['type'])
        && in_array((string)$p['type'], ['track', 'profile_set', 'profile_init', 'track_signup'], true)) {
        return 'sensors';
    }
    if ((isset($p['userloop_events']) && is_array($p['userloop_events']))
        || ((string)($p['source'] ?? '') === 'userloop' && isset($p['events']) && is_array($p['events']))
        || (isset($p['event']) && (isset($p['distinct_id']) || isset($p['user_id'])))) {
        return 'userloop';
    }
    if ((isset($p[0]) && is_array($p[0]) && isset($p[0]['subscriptionType']) && isset($p[0]['objectId']))
        || (isset($p['hubspot_events']) && is_array($p['hubspot_events']))
        || (isset($p['subscriptionType']) && isset($p['objectId']))
        || (isset($p['vid']) && isset($p['properties']) && is_array($p['properties']))) {
        return 'hubspot';
    }
    if (!empty($p['shopify_topic']) || !empty($p['_shopify_topic'])
        || (isset($p['id']) && (isset($p['line_items']) || isset($p['checkout_token'])
            || (isset($p['orders_count']) && array_key_exists('email', $p))))) {
        return 'shopify';
    }
    return 'generic';
}

/** Segment /v1/batch → 归一化事件数组 */
function ingest_segment_to_events(array $p): array {
    $out = [];
    foreach ((array)($p['batch'] ?? []) as $el) {
        if (!is_array($el)) continue;
        $type = (string)($el['type'] ?? '');
        $anonymous = (string)($el['anonymousId'] ?? '');
        $userId = (string)($el['userId'] ?? '');
        $visitor = $anonymous !== '' ? $anonymous : $userId;
        $msg = (string)($el['messageId'] ?? md5($type . '|' . $anonymous . '|' . (string)($el['timestamp'] ?? '')));
        $props = (array)($el['properties'] ?? []);
        $traits = array_merge((array)($el['traits'] ?? []), (array)($el['context']['traits'] ?? []));
        $email = (string)($traits['email'] ?? ($props['email'] ?? ''));
        $phone = (string)($traits['phone'] ?? ($props['phone'] ?? ''));
        $member = $userId !== '' ? ('member:' . $userId) : '';

        if ($type === 'identify') {
            $out[] = ['event' => 'contact_sync', 'visitor_id' => $visitor, 'member_id' => $member,
                'email' => $email, 'phone' => $phone, 'properties' => $traits, 'message_id' => $msg];
        } elseif ($type === 'page') {
            $out[] = ['event' => 'page_view', 'visitor_id' => $visitor, 'member_id' => $member,
                'email' => $email, 'phone' => $phone,
                'properties' => array_merge($props, ['page' => $el['name'] ?? '', 'category' => $el['category'] ?? '']),
                'message_id' => $msg];
        } elseif ($type === 'group') {
            $out[] = ['event' => 'contact_sync', 'visitor_id' => $visitor, 'member_id' => $member,
                'email' => $email, 'phone' => $phone,
                'properties' => array_merge($traits, ['segment_group' => $el['groupId'] ?? '']), 'message_id' => $msg];
        } elseif ($type === 'track' && ($el['event'] ?? '') !== '') {
            $out[] = ['event' => (string)$el['event'], 'visitor_id' => $visitor, 'member_id' => $member,
                'email' => $email, 'phone' => $phone, 'properties' => array_merge($props, $traits), 'message_id' => $msg];
        }
    }
    return $out;
}

/** GA4 Measurement Protocol → 归一化事件数组 */
function ingest_ga4_to_events(array $p): array {
    $out = [];
    $client = (string)($p['client_id'] ?? '');
    foreach ((array)($p['events'] ?? []) as $el) {
        if (!is_array($el) || empty($el['name'])) continue;
        $params = (array)($el['params'] ?? []);
        $out[] = ['event' => (string)$el['name'], 'visitor_id' => $client, 'member_id' => '',
            'email' => (string)($params['email'] ?? ''), 'phone' => (string)($params['phone'] ?? ''),
            'properties' => $params,
            'message_id' => md5((string)$el['name'] . '|' . $client . '|' . (string)($params['ts'] ?? '') . '|' . (string)($el['timestamp'] ?? ''))];
    }
    return $out;
}

/** 神策 sensorsdata → 归一化事件数组 */
function ingest_sensors_to_events(array $p): array {
    $type = (string)($p['type'] ?? '');
    $distinct = (string)($p['distinct_id'] ?? $p['anonymous_id'] ?? '');
    $props = (array)($p['properties'] ?? []);
    $email = (string)($props['$email'] ?? ($props['email'] ?? ''));
    $phone = (string)($props['$phone'] ?? ($props['phone'] ?? ''));
    $member = (!empty($p['$is_login'])) ? ('member:' . $distinct) : '';
    if ($type === 'track' && ($p['event'] ?? '') !== '') {
        $event = (string)$p['event'];
        if (str_starts_with($event, '$')) $event = ltrim($event, '$');
        return [['event' => $event, 'visitor_id' => $distinct, 'member_id' => $member, 'email' => $email,
            'phone' => $phone, 'properties' => $props,
            'message_id' => md5($event . '|' . $distinct . '|' . (string)($p['time'] ?? ''))]];
    }
    if ($type === 'profile_set' || $type === 'profile_init') {
        return [['event' => 'contact_sync', 'visitor_id' => $distinct, 'member_id' => $member, 'email' => $email,
            'phone' => $phone, 'properties' => $props,
            'message_id' => md5('profile|' . $distinct . '|' . (string)($p['time'] ?? ''))]];
    }
    return [];
}

/**
 * UserLoop 原生事件（单条 / 批量 / MySQL-SQLite 导出行）→ 归一化事件数组
 * 严格对齐生产 UserLoop events 表结构：(id, user_id, distinct_id, event, props, source, event_id, created_at)
 */
function ingest_userloop_to_events(array $p): array {
    $items = [];
    if (isset($p['userloop_events']) && is_array($p['userloop_events'])) {
        $items = $p['userloop_events'];
    } elseif (isset($p['events']) && is_array($p['events'])) {
        $items = $p['events'];
    } else {
        $items = [$p];
    }

    $out = [];
    foreach ($items as $el) {
        if (!is_array($el)) continue;
        $event = trim((string)($el['event'] ?? ''));
        if ($event === '') continue;

        $rawProps = $el['props'] ?? $el['properties'] ?? [];
        if (is_string($rawProps)) {
            $decoded = json_decode($rawProps, true);
            $props = is_array($decoded) ? $decoded : [];
        } elseif (is_array($rawProps)) {
            $props = $rawProps;
        } else {
            $props = [];
        }

        $distinct = trim((string)($el['distinct_id'] ?? $props['openflow_visitor_id'] ?? $el['user_id'] ?? ''));
        $ulUserId = trim((string)($el['user_id'] ?? ''));
        $email = strtolower(trim((string)($el['email'] ?? $props['email'] ?? '')));
        $phone = trim((string)($el['phone'] ?? $props['phone'] ?? ''));
        $memberRaw = trim((string)($el['member_id'] ?? $props['openflow_member_id'] ?? ''));
        $member = $memberRaw !== '' ? (str_starts_with($memberRaw, 'member:') ? $memberRaw : 'member:' . $memberRaw) : '';
        $src = trim((string)($el['source'] ?? 'userloop'));
        $createdAt = trim((string)($el['created_at'] ?? $el['ts'] ?? ''));

        $rawEventId = trim((string)($el['event_id'] ?? $el['message_id'] ?? ''));
        if ($rawEventId !== '') {
            // 保留来自 openflow 的原 event_id 以便与 events.message_id 自然去重；其余加 ul_ 前缀防撞车
            $msgId = ($src === 'openflow' || strlen($rawEventId) <= 64)
                ? substr($rawEventId, 0, 64)
                : ('ul_' . substr(hash('sha256', $rawEventId), 0, 32));
        } else {
            $rowId = isset($el['id']) ? (string)$el['id'] : '';
            $msgId = 'ul_' . substr(hash('sha256', $src . '|' . $rowId . '|' . $distinct . '|' . $event . '|' . $createdAt), 0, 32);
        }

        if (!isset($props['url_path']) && !empty($props['page']) && is_string($props['page'])) {
            $props['url_path'] = $props['page'];
        } elseif (!isset($props['url_path']) && !empty($props['url']) && is_string($props['url'])) {
            $props['url_path'] = $props['url'];
        }
        if (!isset($props['referrer']) && isset($props['ref']) && is_string($props['ref'])) {
            $props['referrer'] = $props['ref'];
        }
        $props['source'] = $src;
        if ($ulUserId !== '') $props['userloop_user_id'] = $ulUserId;
        if ($createdAt !== '') $props['source_created_at'] = $createdAt;

        $out[] = [
            'event'            => $event,
            'visitor_id'       => $distinct,
            'member_id'        => $member,
            'email'            => $email,
            'phone'            => $phone,
            'userloop_user_id' => $ulUserId,
            'properties'       => $props,
            'message_id'       => $msgId,
            'created_at'       => $createdAt,
        ];
    }
    return $out;
}

/**
 * Shopify Webhook → 归一化事件数组（orders / checkouts / refunds / customers）
 */
function ingest_shopify_to_events(array $p): array {
    $topic = strtolower(trim((string)($p['shopify_topic'] ?? $p['_shopify_topic'] ?? ($_SERVER['HTTP_X_SHOPIFY_TOPIC'] ?? ''))));
    $objId = (string)($p['id'] ?? $p['token'] ?? $p['checkout_token'] ?? '');
    $customer = is_array($p['customer'] ?? null) ? $p['customer'] : [];
    $email = strtolower(trim((string)($p['email'] ?? $p['contact_email'] ?? $customer['email'] ?? '')));
    $phone = trim((string)($p['phone'] ?? $customer['phone'] ?? ''));
    $custId = (string)($customer['id'] ?? (isset($p['orders_count']) ? ($p['id'] ?? '') : ''));
    $visitor = $custId !== '' ? ('shopify:' . $custId) : ($email !== '' ? ('shopify:' . substr(md5($email), 0, 12)) : ('shopify:' . $objId));

    $event = 'shopify_event';
    if ($topic !== '') {
        if (str_contains($topic, 'order') && str_contains($topic, 'cancel')) $event = 'order_cancelled';
        elseif (str_contains($topic, 'refund')) $event = 'order_refunded';
        elseif (str_contains($topic, 'order')) $event = 'purchase';
        elseif (str_contains($topic, 'checkout')) $event = 'checkout_started';
        elseif (str_contains($topic, 'customer')) $event = 'contact_sync';
        else $event = 'shopify_' . preg_replace('/[^a-z0-9_]+/', '_', $topic);
    } elseif (isset($p['line_items']) && !isset($p['checkout_token'])) {
        $event = 'purchase';
    } elseif (isset($p['checkout_token'])) {
        $event = 'checkout_started';
    } elseif (isset($p['orders_count'])) {
        $event = 'contact_sync';
    }

    $props = [
        'source'            => 'shopify',
        'shopify_topic'     => $topic,
        'shopify_id'        => $objId,
        'order_number'      => (string)($p['order_number'] ?? $p['name'] ?? ''),
        'amount'            => (float)($p['total_price'] ?? $p['subtotal_price'] ?? 0),
        'currency'          => (string)($p['currency'] ?? ''),
        'financial_status'  => (string)($p['financial_status'] ?? ''),
        'line_items_count'  => is_array($p['line_items'] ?? null) ? count($p['line_items']) : 0,
    ];
    if ($email !== '') $props['email'] = $email;
    if ($phone !== '') $props['phone'] = $phone;

    $updatedAt = (string)($p['updated_at'] ?? $p['created_at'] ?? '');
    $msgId = 'shopify_' . substr(hash('sha256', $topic . '|' . $objId . '|' . $event . '|' . $updatedAt), 0, 32);

    return [[
        'event'      => $event,
        'visitor_id' => $visitor,
        'member_id'  => '',
        'email'      => $email,
        'phone'      => $phone,
        'properties' => $props,
        'message_id' => $msgId,
        'created_at' => (string)($p['created_at'] ?? ''),
    ]];
}

/**
 * HubSpot Webhook（批量数组 / 单事件 / Contact 对象）→ 归一化事件数组
 */
function ingest_hubspot_to_events(array $p): array {
    // 1. Contact 对象形态（含 vid + properties）
    if (isset($p['vid']) && isset($p['properties']) && is_array($p['properties'])) {
        $vid = (string)$p['vid'];
        $rawProps = $p['properties'];
        $flat = [];
        foreach ($rawProps as $k => $v) {
            $flat[(string)$k] = is_array($v) && array_key_exists('value', $v) ? $v['value'] : $v;
        }
        $email = strtolower(trim((string)($flat['email'] ?? '')));
        $phone = trim((string)($flat['phone'] ?? ''));
        $flat['source'] = 'hubspot';
        $flat['hubspot_vid'] = $vid;
        return [[
            'event'      => 'contact_sync',
            'visitor_id' => 'hubspot:' . $vid,
            'member_id'  => '',
            'email'      => $email,
            'phone'      => $phone,
            'properties' => $flat,
            'message_id' => 'hs_vid_' . substr(hash('sha256', $vid . '|' . $email . '|' . (string)($flat['lastmodifieddate'] ?? '')), 0, 32),
        ]];
    }

    // 2. Webhook 批量或单事件形态
    $items = [];
    if (isset($p['hubspot_events']) && is_array($p['hubspot_events'])) {
        $items = $p['hubspot_events'];
    } elseif (isset($p[0]) && is_array($p[0])) {
        $items = $p;
    } else {
        $items = [$p];
    }

    $out = [];
    foreach ($items as $el) {
        if (!is_array($el) || empty($el['subscriptionType'])) continue;
        $subType = strtolower((string)$el['subscriptionType']);
        $objId = (string)($el['objectId'] ?? '');
        $propName = strtolower((string)($el['propertyName'] ?? ''));
        $propVal = (string)($el['propertyValue'] ?? '');
        $eventId = (string)($el['eventId'] ?? '');
        $occurredAt = isset($el['occurredAt']) ? (int)$el['occurredAt'] : 0;

        $event = 'hubspot_' . preg_replace('/[^a-z0-9_]+/', '_', $subType);
        if (str_starts_with($subType, 'contact.')) {
            $event = 'contact_sync';
        } elseif (str_starts_with($subType, 'deal.')) {
            $event = ($propName === 'dealstage' && strtolower($propVal) === 'closedwon') ? 'purchase' : 'deal_updated';
        }

        $email = '';
        $phone = '';
        if ($propName === 'email') $email = strtolower(trim($propVal));
        if ($propName === 'phone') $phone = trim($propVal);
        if ($email === '' && !empty($el['email'])) $email = strtolower(trim((string)$el['email']));

        $props = [
            'source'            => 'hubspot',
            'subscription_type' => $subType,
            'hubspot_object_id' => $objId,
            'hubspot_portal_id' => (string)($el['portalId'] ?? ''),
            'property_name'     => $propName,
            'property_value'    => $propVal,
        ];
        if ($email !== '') $props['email'] = $email;
        if ($phone !== '') $props['phone'] = $phone;

        $msgId = $eventId !== ''
            ? substr('hs_' . $eventId, 0, 64)
            : ('hs_' . substr(hash('sha256', $subType . '|' . $objId . '|' . $propName . '|' . $propVal . '|' . $occurredAt), 0, 32));

        $out[] = [
            'event'      => $event,
            'visitor_id' => 'hubspot:' . ($objId !== '' ? $objId : md5($msgId)),
            'member_id'  => '',
            'email'      => $email,
            'phone'      => $phone,
            'properties' => $props,
            'message_id' => $msgId,
            'created_at' => $occurredAt > 0 ? gmdate('Y-m-d\TH:i:s\Z', (int)floor($occurredAt / 1000)) : '',
        ];
    }
    return $out;
}

/**
 * 统一入口：识别格式 → 原报文归档 → 归一化 → 逐条幂等落 CDP
 *
 * @param array<string,mixed> $payload
 * @param array<string,mixed> $opts  archive(bool, 默认 true), archive_key(string), tenant(string)
 * @return array<string,mixed>
 */
function ingest_handle_formatted(array $payload, array $opts = []): array {
    $fmt = ingest_detect_format($payload);
    if ($fmt === 'generic') return ['ok' => false, 'error' => 'unsupported_format', 'detected' => $fmt];

    $events = match ($fmt) {
        'segment'  => ingest_segment_to_events($payload),
        'ga4'      => ingest_ga4_to_events($payload),
        'sensors'  => ingest_sensors_to_events($payload),
        'userloop' => ingest_userloop_to_events($payload),
        'shopify'  => ingest_shopify_to_events($payload),
        'hubspot'  => ingest_hubspot_to_events($payload),
        default    => [],
    };

    // 1. 原始报文归档（默认开启；重放时传 archive=false 避免二次写入）
    $archiveKey = (string)($opts['archive_key'] ?? '');
    $archived = false;
    if (($opts['archive'] ?? true) !== false) {
        try {
            require_once __DIR__ . '/RawEventArchive.php';
            $first = $events[0] ?? [];
            $arch = raw_event_archive_put([
                'archive_key' => $archiveKey,
                'source'      => 'ingest:' . $fmt,
                'tenant'      => (string)($opts['tenant'] ?? 'default'),
                'event_name'  => (string)($first['event'] ?? ''),
                'distinct_id' => (string)($first['visitor_id'] ?? ''),
                'user_id'     => (string)($first['userloop_user_id'] ?? ''),
                'event_id'    => count($events) === 1 ? (string)($first['message_id'] ?? '') : '',
                'raw_payload' => $payload,
                'received_at' => (string)($first['created_at'] ?? gmdate('Y-m-d\TH:i:s\Z')),
            ]);
            $archiveKey = $arch['archive_key'];
            $archived = $arch['inserted'];
        } catch (\Throwable $e) {
            // 归档失败不阻断主链路
        }
    }

    if (!class_exists('CdpSystem') && is_file(__DIR__ . '/CdpSystem.php')) {
        require_once __DIR__ . '/CdpSystem.php';
    }
    if (is_file(__DIR__ . '/CdpIdentityStore.php')) {
        require_once __DIR__ . '/CdpIdentityStore.php';
    }

    $count = 0;
    $errs = 0;
    foreach ($events as $e) {
        try {
            $visitor = (string)($e['visitor_id'] ?? '');
            $memberId = trim((string)($e['member_id'] ?? ''));
            if ($memberId !== '' && str_starts_with($memberId, 'member:')) {
                $memberId = substr($memberId, 7);
            }
            $email = strtolower(trim((string)($e['email'] ?? '')));
            $phone = trim((string)($e['phone'] ?? ''));
            $ulUserId = trim((string)($e['userloop_user_id'] ?? ''));
            $props = is_array($e['properties'] ?? null) ? $e['properties'] : [];
            if ($email !== '' && empty($props['email'])) $props['email'] = $email;
            if ($phone !== '' && empty($props['phone'])) $props['phone'] = $phone;
            if ($memberId !== '' && empty($props['member_id'])) $props['member_id'] = $memberId;
            if (!empty($e['message_id'])) $props['_event_id'] = (string)$e['message_id'];
            $props['_ingest_format'] = $fmt;
            if ($archiveKey !== '') $props['_raw_archive_key'] = $archiveKey;

            // 同步沉淀 SQLite 唯一真源身份关系
            if (function_exists('cid_identity_merge_row')
                && ($email !== '' || $phone !== '' || $memberId !== '' || $ulUserId !== '')) {
                cid_identity_merge_row([
                    'distinct_id'      => $visitor,
                    'member_id'        => $memberId,
                    'email'            => $email,
                    'phone'            => $phone,
                    'userloop_user_id' => $ulUserId,
                    'event_count_delta'=> 1,
                ], 'ingest:' . $fmt);
            }

            if (class_exists('CdpSystem')) {
                CdpSystem::track((string)($e['event'] ?? 'unknown'), $props, $visitor);
                $count++;
            }
        } catch (\Throwable $ex) {
            $errs++;
        }
    }

    return [
        'ok'          => true,
        'format'      => $fmt,
        'ingested'    => $count,
        'errors'      => $errs,
        'archive_key' => $archiveKey,
        'archived'    => $archived,
    ];
}

}
