<?php
declare(strict_types=1);

// Phase 7: upselling after booking (feature `addon_upsell`), channel manager groundwork (feature `channel_manager`),
// online check-in with arrival time and guest names only (feature `digital_checkin`).

/* ======================= Upselling ======================= */

const ADDON_ORDER_STATUSES = ['requested' => 'Asked', 'accepted' => 'Added', 'declined' => 'Declined'];

/**
 * Extras a guest can still add to a confirmed booking: switched on for "after booking", matching the rooms, dates, stay length
 * and notice time, and not already on the booking or asked for.
 */
function upsell_offers(array $p, array $b): array
{
    if ($b['status'] !== 'confirmed' || $b['check_in'] <= property_today($p) || $b['source'] === 'ota' || !feature_on('addon_upsell', (int)$p['id'])) return [];
    $rt = array_map('intval', array_column(rows('SELECT room_type_id FROM booking_rooms WHERE property_id = ? AND booking_id = ?', [$p['id'], $b['id']]), 'room_type_id'));
    $taken = array_map('intval', array_merge(
        array_column(rows('SELECT addon_id FROM booking_addons WHERE property_id = ? AND booking_id = ? AND addon_id IS NOT NULL', [$p['id'], $b['id']]), 'addon_id'),
        array_column(rows("SELECT addon_id FROM addon_orders WHERE property_id = ? AND booking_id = ? AND status <> 'declined'", [$p['id'], $b['id']]), 'addon_id')));
    $out = [];
    foreach (active_addons((int)$p['id']) as $a) {
        if (!$a['offer_after_booking'] || in_array((int)$a['id'], $taken, true)) continue;
        if (addon_offerable($p, $a, $b['check_in'], $rt, true, (int)$b['nights']) === null) $out[] = $a;
    }
    return $out;
}

/**
 * The guest asks for an extra. Nothing is charged online: staff add it to the booking, and it is paid like the rest of the balance.
 * Returns [order id or null, error or null].
 */
function request_addon_order(array $p, array $b, int $addonId, array $in): array
{
    $offers = array_column(upsell_offers($p, $b), null, 'id');
    if (!isset($offers[$addonId])) return [null, 'This extra can\'t be added now. Please contact us.'];
    if ((int)val("SELECT COUNT(*) FROM addon_orders WHERE property_id = ? AND booking_id = ? AND created_at >= ?", [$p['id'], $b['id'], date('Y-m-d H:i:s', time() - 86400)]) >= 10) return [null, 'Please contact us to add more.'];
    $rt = array_map('intval', array_column(rows('SELECT room_type_id FROM booking_rooms WHERE property_id = ? AND booking_id = ?', [$p['id'], $b['id']]), 'room_type_id'));
    $res = addons_price($p, $b['check_in'], $b['check_out'], (int)$b['adults'] + (int)$b['children'], $rt, [$addonId => ['qty' => max(1, (int)($in['qty'] ?? 1)), 'info' => (array)($in['info'] ?? [])]], true, (int)$b['nights']);
    if ($res['errors']) return [null, reset($res['errors'])];
    $l = $res['lines'][0];
    $id = insert('addon_orders', ['property_id' => $p['id'], 'booking_id' => $b['id'], 'addon_id' => $addonId, 'quantity' => $l['quantity'], 'info' => $l['info'] ? e_json($l['info']) : null,
        'total' => $l['total'], 'status' => 'requested', 'created_at' => now()]);
    log_activity('addon.ordered', ['property_id' => (int)$p['id'], 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference'], 'addon' => $l['name'], 'total' => $l['total']]]);
    queue_owner_email($b, 'addon_requested');
    return [$id, null];
}

/** Staff accept (adds it to the booking at the price the guest saw) or decline. Returns an error or null. */
function decide_addon_order(array $p, array $b, array $o, bool $accept, int $userId): ?string
{
    if ($o['status'] !== 'requested') return 'Already answered.';
    if (!$accept) {
        update_where('addon_orders', ['status' => 'declined', 'decided_by' => $userId, 'decided_at' => now()], 'id = ? AND property_id = ?', [$o['id'], $p['id']]);
        return null;
    }
    if (!in_array($b['status'], ['confirmed', 'checked_in'], true)) return 'This booking can no longer change.';
    $a = row('SELECT * FROM addons WHERE id = ? AND property_id = ?', [$o['addon_id'], $p['id']]);
    if (!$a) return 'This extra no longer exists.';
    $mult = $a['pricing_type'] === 'per_item' ? (int)$o['quantity'] : (to_cents($a['price']) > 0 ? (int)round(to_cents($o['total']) / to_cents($a['price'])) : 1);
    $b = booking_addon_add($b, ['addon_id' => (int)$a['id'], 'name' => $a['name'], 'pricing_type' => $a['pricing_type'], 'unit_price' => from_cents($mult ? intdiv(to_cents($o['total']), max(1, $mult)) : 0),
        'quantity' => (int)$o['quantity'], 'multiplier' => $mult, 'total' => $o['total'], 'taxable' => (int)$a['taxable'], 'info' => json_decode((string)$o['info'], true) ?: []]);
    $lineId = (int)val('SELECT MAX(id) FROM booking_addons WHERE property_id = ? AND booking_id = ?', [$p['id'], $b['id']]);
    update_where('addon_orders', ['status' => 'accepted', 'booking_addon_id' => $lineId, 'decided_by' => $userId, 'decided_at' => now()], 'id = ? AND property_id = ?', [$o['id'], $p['id']]);
    return null;
}

/** Results per extra: sold with bookings, asked for after booking, added, and income from live bookings. */
function upsell_results(int $pid): array
{
    $out = [];
    foreach (rows('SELECT id, name, is_active, offer_after_booking FROM addons WHERE property_id = ? ORDER BY sort_order, id', [$pid]) as $a) $out[(int)$a['id']] = $a + ['with_booking' => 0, 'asked' => 0, 'added' => 0, 'revenue' => 0];
    $live = "b.status IN ('confirmed', 'checked_in', 'checked_out', 'no_show') AND b.is_test = 0";
    foreach (rows("SELECT ba.addon_id, COUNT(*) AS n, SUM(ba.total) AS t, SUM(o.id IS NULL) AS direct FROM booking_addons ba JOIN bookings b ON b.id = ba.booking_id AND b.property_id = ba.property_id
        LEFT JOIN addon_orders o ON o.booking_addon_id = ba.id AND o.property_id = ba.property_id WHERE ba.property_id = ? AND $live GROUP BY ba.addon_id", [$pid]) as $r) {
        if (!isset($out[(int)$r['addon_id']])) continue;
        $out[(int)$r['addon_id']]['with_booking'] = (int)$r['direct'];
        $out[(int)$r['addon_id']]['revenue'] = to_cents($r['t']);
    }
    foreach (rows('SELECT addon_id, COUNT(*) AS n, SUM(status = \'accepted\') AS ok FROM addon_orders WHERE property_id = ? GROUP BY addon_id', [$pid]) as $r) {
        if (!isset($out[(int)$r['addon_id']])) continue;
        $out[(int)$r['addon_id']]['asked'] = (int)$r['n'];
        $out[(int)$r['addon_id']]['added'] = (int)$r['ok'];
    }
    return $out;
}

/* ======================= Channel manager groundwork ======================= */

// No provider is connected yet. These are the ones the mapping screen offers; adding one later means writing a ChannelProvider.
const CHANNEL_PROVIDERS = ['channex' => 'Channex', 'siteminder' => 'SiteMinder', 'other' => 'Other'];

/** What a connected channel manager must do. Nothing implements it yet; changes wait in channel_outbox until one does. */
interface ChannelProvider
{
    /** Sends availability for one mapped room type and date range. Returns true when the provider accepted it. */
    public function pushAvailability(array $mapping, array $days): bool;
    /** Sends rates for one mapped room type and date range. */
    public function pushRates(array $mapping, array $days): bool;
    /** New, changed and cancelled reservations since the last call, to turn into bookings (external_provider + external_booking_id). */
    public function fetchReservations(array $property, ?string $since): array;
}

/**
 * Notes that availability or rates changed for some nights, for every mapped provider. Pending notes for the same
 * provider, kind and room type are merged into one date range, so a busy day makes a few rows, not thousands.
 */
function channel_note_change(int $pid, string $kind, string $from, string $toEx, ?int $roomTypeId = null): void
{
    if (!feature_on('channel_manager', $pid)) return;
    $maps = rows('SELECT DISTINCT provider, room_type_id FROM channel_mappings WHERE property_id = ?' . ($roomTypeId ? ' AND room_type_id = ?' : ''), $roomTypeId ? [$pid, $roomTypeId] : [$pid]);
    foreach ($maps as $m) {
        $open = row("SELECT * FROM channel_outbox WHERE property_id = ? AND provider = ? AND kind = ? AND room_type_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1", [$pid, $m['provider'], $kind, $m['room_type_id']]);
        if ($open) update_where('channel_outbox', ['date_from' => min($open['date_from'], $from), 'date_to' => max($open['date_to'], $toEx), 'updated_at' => now()], 'id = ? AND property_id = ?', [$open['id'], $pid]);
        else insert('channel_outbox', ['property_id' => $pid, 'provider' => $m['provider'], 'kind' => $kind, 'room_type_id' => $m['room_type_id'], 'date_from' => $from, 'date_to' => $toEx,
            'status' => 'pending', 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }
}

/** Nightly: notes nobody can send (no provider connected) older than 30 days are removed, so the table stays small. */
function prune_channel_outbox(): int
{
    return q("DELETE FROM channel_outbox WHERE status IN ('pending', 'skipped') AND updated_at < ?", [date('Y-m-d H:i:s', time() - 30 * 86400)])->rowCount();
}

/* ======================= Online check-in ======================= */

const REGISTRATION_KEEP_DAYS = 30; // names are deleted this many days after check-out

/** Can the guest fill in online check-in now? Confirmed, until the end of the check-in day. */
function checkin_open(array $p, array $b): bool
{
    return feature_on('digital_checkin', (int)$p['id']) && $b['status'] === 'confirmed' && $b['check_in'] >= property_today($p) && $b['source'] !== 'ota';
}

function booking_registration(array $b): ?array
{
    $r = row('SELECT * FROM guest_registrations WHERE property_id = ? AND booking_id = ?', [$b['property_id'], $b['id']]);
    if (!$r) return null;
    $r['guests'] = rows('SELECT full_name, is_child FROM registration_guests WHERE property_id = ? AND registration_id = ? ORDER BY id', [$b['property_id'], $r['id']]);
    return $r;
}

/** Saves arrival time and the names of everyone staying. No documents or ID numbers. Returns errors (empty = saved). */
function save_registration(array $p, array $b, array $in): array
{
    if (!checkin_open($p, $b)) return ['arrival_time' => 'Online check-in is closed for this booking.'];
    $e = [];
    $time = trim((string)($in['arrival_time'] ?? ''));
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) $e['arrival_time'] = 'Choose your arrival time.';
    $count = min(20, (int)$b['adults'] + (int)$b['children']);
    $names = [];
    for ($i = 0; $i < $count; $i++) {
        $n = trim((string)($in['names'][$i] ?? ''));
        if ($i === 0 && mb_strlen($n) < 2) $e['names'] = 'Enter the name of at least the main guest.';
        if (mb_strlen($n) > 120) $e['names'] = 'Names can be up to 120 characters.';
        if ($n !== '') $names[] = [$n, $i >= (int)$b['adults'] ? 1 : 0];
    }
    $note = trim((string)($in['note'] ?? ''));
    if (mb_strlen($note) > 500) $e['note'] = 'Keep the note under 500 characters.';
    if ($e) return $e;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        q('INSERT INTO guest_registrations (property_id, booking_id, arrival_time, note, submitted_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE arrival_time = VALUES(arrival_time), note = VALUES(note), updated_at = VALUES(updated_at), id = LAST_INSERT_ID(id)', [$p['id'], $b['id'], $time . ':00', $note ?: null, now(), now()]);
        $rid = (int)$pdo->lastInsertId();
        q('DELETE FROM registration_guests WHERE property_id = ? AND registration_id = ?', [$p['id'], $rid]);
        foreach ($names as [$n, $child]) insert('registration_guests', ['property_id' => $p['id'], 'registration_id' => $rid, 'full_name' => $n, 'is_child' => $child, 'created_at' => now()]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
    log_activity('booking.checkin_online', ['property_id' => (int)$p['id'], 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference'], 'arrival_time' => $time]]);
    return [];
}

/** Nightly: guest names are kept only until REGISTRATION_KEEP_DAYS after check-out. Returns registrations removed. */
function purge_old_registrations(): int
{
    return q('DELETE r FROM guest_registrations r JOIN bookings b ON b.id = r.booking_id AND b.property_id = r.property_id WHERE b.check_out < ?',
        [date('Y-m-d', strtotime('-' . REGISTRATION_KEEP_DAYS . ' days'))])->rowCount();
}
