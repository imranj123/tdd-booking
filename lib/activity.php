<?php
declare(strict_types=1);

// Entries are only ever added. Nothing in the app edits one; `seal` shows if one was changed in the database.
// Options: property_id, user_id, entity_type, entity_id, meta (array). Never put secrets in meta.
function log_activity(string $action, array $o = []): void
{
    if (!empty($GLOBALS['__quiet_log'])) return; // sample bookings of the demo property
    $uid = array_key_exists('user_id', $o) ? $o['user_id'] : (current_user()['id'] ?? null);
    $e = [
        'property_id' => $o['property_id'] ?? null,
        'user_id' => $uid,
        'action' => $action,
        'entity_type' => $o['entity_type'] ?? null,
        'entity_id' => $o['entity_id'] ?? null,
        'meta' => !empty($o['meta']) ? e_json($o['meta']) : null,
        'ip' => client_ip() ?: null,
        'created_at' => now(),
    ];
    insert('activity_logs', $e + ['seal' => activity_seal($e)]);
}

// The IP address is left out because clean-up removes it after a year. MySQL reorders JSON keys, so they are sorted first.
function activity_seal(array $e): string
{
    $sort = function ($v) use (&$sort) {
        if (!is_array($v)) return $v;
        ksort($v);
        return array_map($sort, $v);
    };
    $parts = [];
    foreach (['property_id', 'user_id', 'action', 'entity_type', 'entity_id', 'created_at'] as $k) $parts[] = $e[$k] === null ? null : (string)$e[$k];
    $parts[] = $e['meta'] === null ? null : $sort(json_decode((string)$e['meta'], true));
    return hash_hmac('sha256', e_json($parts), hash_hmac('sha256', 'activity-log', app_key(), true));
}

// IDs of entries that no longer match their seal, or that lost it. Deleted entries can't be detected this way.
function activity_changed_ids(array $entries): array
{
    $old = (int)platform_setting('activity_unsealed_up_to', '0');
    $bad = [];
    foreach ($entries as $e) {
        if ($e['seal'] === null ? (int)$e['id'] > $old : !hash_equals($e['seal'], activity_seal($e))) $bad[] = (int)$e['id'];
    }
    return $bad;
}

// What a save changed: [field => ['from' => old, 'to' => new]]. Never use it for secrets.
function change_set(array $before, array $after): array
{
    $norm = function ($v): string {
        $s = is_array($v) ? e_json($v) : (string)$v;
        if (preg_match('/^\d\d:\d\d$/', $s)) return $s . ':00';
        if ($s !== '' && ($s[0] === '[' || $s[0] === '{') && is_array($j = json_decode($s, true))) return e_json($j);
        return $s;
    };
    $short = fn(string $s): ?string => $s === '' ? null : (mb_strlen($s) > 120 ? mb_substr($s, 0, 119) . '…' : $s);
    $out = [];
    foreach ($after as $k => $v) {
        if ($k === 'updated_at') continue;
        $a = $norm($before[$k] ?? null);
        $b = $norm($v);
        if ($a !== $b) $out[$k] = ['from' => $short($a), 'to' => $short($b)];
    }
    return $out;
}

// Routine entries go after a year and older IP addresses are cleared. Bookings, money, prices, settings and team changes stay.
// The login limit only looks at the last minutes, so this never affects it.
const ACTIVITY_ROUTINE = ['auth.login', 'auth.logout', 'auth.login_failed', 'auth.code_failed', 'auth.password_reset_requested', 'dashboard.switched', 'dashboard.switch_denied',
    'ical.imported', 'ical.import_failed', 'fx.refresh_failed', 'payment.unknown_order', 'payment.invalid_notification'];

function clean_activity_log(int $limit = 5000): int
{
    $cut = date('Y-m-d H:i:s', strtotime('-12 months'));
    $in = implode(', ', array_fill(0, count(ACTIVITY_ROUTINE), '?'));
    $n = q("DELETE FROM activity_logs WHERE created_at < ? AND action IN ($in) ORDER BY id LIMIT $limit", [$cut, ...ACTIVITY_ROUTINE])->rowCount();
    q("UPDATE activity_logs SET ip = NULL WHERE created_at < ? AND ip IS NOT NULL ORDER BY id LIMIT $limit", [$cut]);
    return $n;
}

/* ---------------- Owner view ---------------- */

// Only these actions are shown to a property, in words. Anything else stays in the super admin log.
const ACTIVITY_GROUPS = [
    'bookings' => ['name' => 'Bookings & payments', 'actions' => [
        'booking.held' => 'Guest started a booking', 'booking.confirmed' => 'Booking confirmed', 'booking.cancelled' => 'Booking cancelled', 'booking.expired' => 'Unpaid booking expired',
        'booking.awaiting_approval' => 'Booking request received', 'booking.approval_expired' => 'Booking request expired', 'booking.checked_in' => 'Guest checked in',
        'booking.checked_out' => 'Guest checked out', 'booking.no_show' => 'Marked as no-show', 'booking.price_override' => 'Price changed by staff', 'booking.promo_applied' => 'Promo code used',
        'booking.addon_added' => 'Add-on added to a booking', 'booking.checkin_online' => 'Guest checked in online', 'booking.addon_removed' => 'Add-on removed from a booking', 'booking.note_added' => 'Note added', 'booking.email_resent' => 'Email sent again',
        'bookings.exported' => 'Bookings downloaded', 'report.exported' => 'Report downloaded', 'payment.recorded' => 'Payment recorded', 'payment.refund_recorded' => 'Refund recorded',
        'payment.succeeded' => 'Online payment received', 'payment.declined' => 'Online payment declined', 'payment.failed' => 'Online payment failed', 'payment.amount_mismatch' => 'Payment for a wrong amount',
        'payment.conflict' => 'Payment conflict', 'payment.chargeback' => 'Chargeback', 'payment.recovered' => 'Interrupted payment finished',
        'payment.cancelled_by_guest' => 'Guest cancelled at payment', 'payment_check.resolved' => 'Payment check closed', 'payment.checkout_failed' => 'Payment page could not open',
        'booking.slip_uploaded' => 'Guest sent a bank slip', 'booking.slip_accepted' => 'Bank slip accepted', 'booking.slip_rejected' => 'Bank slip not accepted',
        'voucher.created' => 'Gift voucher sold', 'voucher.sent' => 'Gift voucher emailed', 'voucher.used' => 'Gift voucher used', 'voucher.cancelled' => 'Gift voucher cancelled',
    ]],
    'rates' => ['name' => 'Rooms, rates & calendar', 'actions' => [
        'rates.base_changed' => 'Base rates changed', 'rates.season_created' => 'Season added', 'rates.season_updated' => 'Season changed', 'rates.season_deleted' => 'Season deleted',
        'rates.weekend_changed' => 'Weekend nights changed', 'room_type.created' => 'Room type added', 'room_type.updated' => 'Room type changed', 'room_type.archived' => 'Room type archived',
        'room_type.restored' => 'Room type restored', 'room_type.amenities' => 'Amenities changed', 'unit.created' => 'Room added', 'unit.updated' => 'Room changed',
        'calendar.blocked' => 'Dates blocked', 'calendar.unblocked' => 'Dates unblocked', 'photos.added' => 'Photos added', 'photos.deleted' => 'Photo deleted', 'photos.changed' => 'Photos changed',
        'promo.created' => 'Promotion added', 'promo.updated' => 'Promotion changed', 'promo.deleted' => 'Promotion deleted',
        'addon.ordered' => 'Guest asked for an extra', 'addon.order_decided' => 'Extra request answered', 'channel.mapping_saved' => 'Channel mapping changed',
        'addon.created' => 'Add-on created', 'addon.updated' => 'Add-on changed', 'addon.deleted' => 'Add-on deleted',
    ]],
    'settings' => ['name' => 'Settings & team', 'actions' => [
        'settings.updated' => 'Settings changed', 'property.updated' => 'Property details changed', 'property.created' => 'Property created', 'branding.updated' => 'Branding changed',
        'branding.logo_removed' => 'Logo removed', 'payments.updated' => 'Payment settings changed', 'translations.saved' => 'Translations saved',
        'team.invited' => 'Team member invited', 'team.role_changed' => 'Role changed', 'team.removed' => 'Team member removed', 'property.owner_added' => 'Owner added',
        'admin.opened_dashboard' => BRAND . ' support opened this dashboard', 'domain.added' => 'Domain added', 'domain.verified' => 'Domain verified', 'domain.unverified' => 'Domain no longer verified',
        'property.signed_up' => 'Signed up on the website', 'property.golive_requested' => 'Asked to go live', 'property.went_live' => 'Property went live', 'enquiry.received' => 'Enquiry received', 'quote.sent' => 'Quote sent', 'quote.accepted' => 'Quote booked', 'guest.note_added' => 'Guest note added', 'booking.changed' => 'Booking changed', 'booking.change_requested' => 'Guest asked for a change', 'booking.change_declined' => 'Change request declined', 'maintenance.reported' => 'Repair reported', 'maintenance.resolved' => 'Repair fixed', 'support.opened' => 'Support ticket opened', 'organisation.property_set' => 'Property group changed', 'property.deleted' => 'Property deleted', 'domain.removed' => 'Domain removed', 'domain.primary' => 'Main domain changed',
    ]],
    'channels' => ['name' => 'Channels', 'actions' => [
        'ical.connection_added' => 'Calendar connected', 'ical.connection_url_changed' => 'Calendar link changed', 'ical.connection_paused' => 'Calendar paused', 'ical.connection_resumed' => 'Calendar resumed',
        'ical.connection_deleted' => 'Calendar removed', 'ical.token_regenerated' => 'Export link replaced', 'ical.settings_changed' => 'Channel settings changed',
        'ical.conflict' => 'Double booking warning', 'ical.converted' => 'Channel block turned into a booking',
    ]],
    'billing' => ['name' => BRAND . ' billing', 'actions' => [
        'statement.issued' => 'Statement issued', 'statement.paid' => 'Statement marked as paid', 'statement.void' => 'Statement voided', 'statement.payment_recorded' => 'Statement payment received', 'statement.reminder_sent' => 'Overdue reminder sent',
        'dispute.opened' => 'Charge questioned', 'dispute.accepted' => 'Credit agreed', 'dispute.rejected' => 'Charge kept', 'dispute.withdrawn' => 'Dispute closed',
    ]],
];

function owner_activity_actions(string $group = ''): array
{
    $g = isset(ACTIVITY_GROUPS[$group]) ? [ACTIVITY_GROUPS[$group]] : ACTIVITY_GROUPS;
    return array_merge(...array_values(array_column($g, 'actions')));
}

// Short lines describing one entry. Only known, safe details are shown.
function activity_details(array $e): array
{
    static $labels = null;
    $labels ??= array_map(fn($d) => (string)($d['label'] ?? ''), property_defs());
    $m = $e['meta'] ? (json_decode((string)$e['meta'], true) ?: []) : [];
    $name = fn(string $k): string => ($labels[$k] ?? '') ?: ucfirst(str_replace('_', ' ', $k));
    $show = function ($v) use (&$show): string {
        if ($v === null || $v === '' || $v === []) return 'empty';
        if (is_bool($v)) return $v ? 'yes' : 'no';
        $s = is_array($v) ? implode(', ', array_map($show, $v)) : (string)$v;
        return mb_strlen($s) > 80 ? mb_substr($s, 0, 79) . '…' : $s;
    };
    $out = [];
    foreach (['reference', 'number', 'section', 'name', 'email', 'domain', 'gateway', 'provider', 'role', 'period', 'amount', 'total', 'method', 'channel', 'code', 'count', 'reason', 'why'] as $k) {
        if (isset($m[$k]) && is_scalar($m[$k]) && $m[$k] !== '') $out[] = ($k === 'name' || $k === 'email' ? ucfirst($k) : $name($k)) . ': ' . $show($m[$k]);
    }
    $changes = is_array($m['changes'] ?? null) ? $m['changes'] : [];
    if (is_array($m['from'] ?? null) && is_array($m['to'] ?? null) && !array_is_list($m['from'])) $changes += change_set($m['from'], $m['to']);
    elseif (array_key_exists('from', $m) && array_key_exists('to', $m)) $out[] = $show($m['from']) . ' → ' . $show($m['to']);
    foreach ($m as $k => $v) if (is_array($v) && array_key_exists('from', $v) && array_key_exists('to', $v)) $changes[$k] = $v;
    foreach ($changes as $k => $c) $out[] = $name((string)$k) . ': ' . $show($c['from'] ?? null) . ' → ' . $show($c['to'] ?? null);
    if (!$changes && is_array($m['fields'] ?? null) && $m['fields']) $out[] = 'Changed: ' . implode(', ', array_map($name, array_map('strval', $m['fields'])));
    return $out;
}
