<?php
declare(strict_types=1);

// Phase 5: changing the dates, guests or rooms of a booking. Staff change directly (feature `booking_changes`);
// guests ask and staff approve (feature `guest_change_requests`).
//
// Safety: everything happens in one transaction with the property locked. The booking's own nights are released only inside
// that transaction, so if the new stay can't be secured the transaction rolls back and the old nights are still held.
// The price uses the booking's own tax rates and promotion (as on the day it was booked); add-ons stay as they are.
// Billing needs nothing extra: a booking is billed once by its id, and a later price change becomes a correction line.

const CHANGEABLE_STATUSES = ['confirmed', 'checked_in'];

/** Why this booking can't be changed at all, or null. */
function booking_change_problem(array $b): ?string
{
    if (!in_array($b['status'], CHANGEABLE_STATUSES, true)) return 'Only confirmed or checked-in bookings can be changed.';
    if ($b['source'] === 'ota') return 'Change Airbnb and Booking.com reservations on that site. The calendar follows at the next sync.';
    return null;
}

/** The booking's rooms as a selection [room_type_id => quantity]. */
function booking_selection(array $b): array
{
    $sel = [];
    foreach (rows('SELECT room_type_id FROM booking_rooms WHERE property_id = ? AND booking_id = ?', [$b['property_id'], $b['id']]) as $r) $sel[(int)$r['room_type_id']] = ($sel[(int)$r['room_type_id']] ?? 0) + 1;
    return $sel;
}

/** Validates the requested stay. Returns [stay or null, errors]. Staff may break minimum nights; guests may not. */
function booking_change_input(array $p, array $b, array $in, bool $staff): array
{
    $ci = trim((string)($in['check_in'] ?? ''));
    $co = trim((string)($in['check_out'] ?? ''));
    $e = [];
    $today = property_today($p);
    if ($b['status'] === 'checked_in' && $ci !== $b['check_in']) $e['check_in'] = 'The guest has checked in, so only the check-out date can change.';
    elseif (!valid_date($ci)) $e['check_in'] = 'Choose a check-in date.';
    elseif ($ci < $today && $ci !== $b['check_in']) $e['check_in'] = 'Check-in can\'t be in the past.';
    if (!valid_date($co)) $e['check_out'] = 'Choose a check-out date.';
    elseif (!isset($e['check_in']) && $co <= $ci) $e['check_out'] = 'Check-out must be after check-in.';
    elseif (!isset($e['check_in']) && count(date_range($ci, $co)) > MAX_STAY_NIGHTS) $e['check_out'] = 'Stays can be up to ' . MAX_STAY_NIGHTS . ' nights.';
    elseif ($b['status'] === 'checked_in' && $co <= $today) $e['check_out'] = 'Check-out must be after today. To end the stay now, use Check out.';
    $adults = filter_var($in['adults'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
    $children = filter_var(($in['children'] ?? '') === '' ? '0' : $in['children'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 50]]);
    if ($adults === false) $e['adults'] = 'Choose 1 to 50 adults.';
    if ($children === false) $e['children'] = 'Choose 0 to 50 children.';
    $sel = [];
    if ($staff && isset($in['qty']) && is_array($in['qty'])) {
        foreach ($in['qty'] as $rt => $q) {
            $q = filter_var($q, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 50]]);
            if ($q) $sel[(int)$rt] = $q;
        }
        if (!$sel) $e['qty'] = 'Choose at least one room.';
    } else $sel = booking_selection($b); // guests keep their room types
    if ($e) return [null, $e];
    return [['check_in' => $ci, 'check_out' => $co, 'nights' => count(date_range($ci, $co)), 'adults' => (int)$adults, 'children' => (int)$children, 'selection' => $sel], []];
}

/**
 * Inside a transaction with the property locked and the booking's own nights released: picks units and prices the new stay.
 * Keeps each room's unit when it is still free. Returns [plan or null, error].
 */
function booking_change_plan(array $p, array $b, array $stay, bool $staff): array
{
    $pid = (int)$p['id'];
    $types = [];
    foreach (rows('SELECT * FROM room_types WHERE property_id = ? AND is_active = 1', [$pid]) as $t) $types[(int)$t['id']] = $t;
    $sel = $stay['selection'];
    foreach ($sel as $rt => $q) if (!isset($types[$rt])) return [null, 'Choose rooms from this property.'];
    $whole = array_filter(array_keys($sel), fn($id) => $types[$id]['includes_all_rooms']);
    if ($whole && (count($sel) > 1 || array_sum($sel) > 1)) return [null, $types[reset($whole)]['name'] . ' already includes every room, so book it on its own.'];
    $free = free_units_by_type($pid, $stay['check_in'], $stay['check_out']);
    $current = [];
    foreach (rows('SELECT room_type_id, unit_id FROM booking_rooms WHERE property_id = ? AND booking_id = ? ORDER BY id', [$pid, $b['id']]) as $r) $current[(int)$r['room_type_id']][] = (int)$r['unit_id'];
    $picked = [];
    foreach ($sel as $rt => $q) {
        $list = $free[$rt] ?? [];
        if (count($list) < $q) return [null, count($list) ? 'Only ' . count($list) . ' × ' . $types[$rt]['name'] . ' free for these dates.' : $types[$rt]['name'] . ' is not free for these dates.'];
        $min = min_nights($p, $types[$rt], $stay['check_in']);
        if (!$staff && $stay['nights'] < $min) return [null, $types[$rt]['name'] . " needs a stay of at least $min nights from this date."];
        // Same unit first, so the guest keeps their room where possible.
        usort($list, fn($x, $y) => (int)!in_array((int)$x['id'], $current[$rt] ?? [], true) <=> (int)!in_array((int)$y['id'], $current[$rt] ?? [], true));
        $picked[$rt] = array_slice($list, 0, $q);
    }
    $alloc = allocate_selection($types, $sel, $stay['adults'], $stay['children']);
    if (!$alloc) return [null, 'These rooms can\'t fit ' . $stay['adults'] . ' adults and ' . $stay['children'] . ' children.'];
    $rooms = [];
    foreach ($alloc as $rt => $list) foreach ($list as $i => [$a, $c]) $rooms[] = ['room_type' => $types[$rt], 'adults' => $a, 'children' => $c, 'extra_beds' => 0, 'infants' => 0, 'unit' => $picked[$rt][$i]];
    return [['rooms' => $rooms, 'price' => booking_change_price($p, $b, $stay, $rooms)], null];
}

/** The new price: rooms at today's rates for the new nights, the booking's own promotion and tax rates, add-ons unchanged. */
function booking_change_price(array $p, array $b, array $stay, array $rooms): array
{
    $pb = json_decode((string)$b['price_breakdown'], true) ?: [];
    $snap = ['service_charge_percent' => $pb['service_charge_percent'] ?? $p['service_charge_percent'], 'vat_percent' => $pb['vat_percent'] ?? $p['vat_percent']] + $p;
    $price = price_booking($snap, $stay['check_in'], $stay['check_out'], $rooms, ['promo_code' => $b['promo_code'], 'email' => $b['guest_email'],
        'enforce_lead' => false, 'today' => substr((string)$b['created_at'], 0, 10), 'guests' => $stay['adults'] + $stay['children']]);
    $addons = rows('SELECT * FROM booking_addons WHERE property_id = ? AND booking_id = ?', [$b['property_id'], $b['id']]);
    $addonTotal = array_sum(array_map(fn($a) => to_cents($a['total']), $addons));
    $addonTaxable = array_sum(array_map(fn($a) => $a['taxable'] ? to_cents($a['total']) : 0, $addons));
    $roomNet = to_cents($price['rooms_total']) - to_cents($price['discount']);
    $service = percent_of($roomNet + $addonTaxable, $snap['service_charge_percent'] ?? '0');
    $vat = percent_of($roomNet + $addonTaxable + $service, $snap['vat_percent'] ?? '0');
    $total = $roomNet + $addonTotal + $service + $vat;
    $price['addons'] = $pb['addons'] ?? [];
    $price['addons_total'] = from_cents($addonTotal);
    $price['subtotal'] = from_cents($roomNet + $addonTotal);
    $price['service_charge'] = from_cents($service);
    $price['vat'] = from_cents($vat);
    $price['total'] = from_cents($total);
    return $price;
}

/**
 * Works out the change without saving anything (the transaction is always rolled back).
 * Returns [preview or null, error]. preview: rooms, price, old_total, new_total, difference.
 */
function booking_change_preview(array $p, array $b, array $stay, bool $staff): array
{
    if ($why = booking_change_problem($b)) return [null, $why];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        q('SELECT id FROM properties WHERE id = ? FOR UPDATE', [$p['id']]);
        q('DELETE FROM availability_blocks WHERE property_id = ? AND booking_id = ?', [$p['id'], $b['id']]);
        [$plan, $err] = booking_change_plan($p, $b, $stay, $staff);
    } finally {
        $pdo->rollBack();
    }
    if (!$plan) return [null, $err];
    return [$plan + ['old_total' => $b['total'], 'new_total' => $plan['price']['total'],
        'difference' => from_cents(to_cents($plan['price']['total']) - to_cents($b['total']))], null];
}

/**
 * Saves the change. $o: by ('staff'|'guest'), user_id, total + reason (agreed price, needs bookings.override), request_id.
 * Returns [booking or null, error]. If the new nights can't all be secured nothing changes and the old nights stay held.
 */
function apply_booking_change(array $p, array $b, array $stay, array $o = []): array
{
    $staff = ($o['by'] ?? 'staff') === 'staff' || !empty($o['request_id']);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        q('SELECT id FROM properties WHERE id = ? FOR UPDATE', [$p['id']]);
        $b = row('SELECT * FROM bookings WHERE id = ? AND property_id = ? FOR UPDATE', [$b['id'], $p['id']]);
        if ($why = booking_change_problem($b)) { $pdo->rollBack(); return [null, $why]; }
        $before = booking_change_snapshot($b);
        q('DELETE FROM availability_blocks WHERE property_id = ? AND booking_id = ?', [$p['id'], $b['id']]);
        [$plan, $err] = booking_change_plan($p, $b, $stay, $staff);
        if (!$plan) { $pdo->rollBack(); return [null, $err]; }
        $price = $plan['price'];
        $total = $price['total'];
        $pb = $price;
        $override = null;
        if (isset($o['total']) && $o['total'] !== null && to_cents($o['total']) !== to_cents($total)) {
            $pb['engine_total'] = $total;
            $pb['override_total'] = from_cents(to_cents($o['total']));
            $total = $pb['override_total'];
            $override = $o['reason'];
        }
        $ins = $pdo->prepare('INSERT INTO availability_blocks (property_id, unit_id, date, reason, booking_id, hold_expires_at, created_at) VALUES (?, ?, ?, \'booked\', ?, NULL, ?)');
        q('DELETE FROM booking_rooms WHERE property_id = ? AND booking_id = ?', [$p['id'], $b['id']]);
        foreach ($plan['rooms'] as $i => $r) {
            foreach (date_range($stay['check_in'], $stay['check_out']) as $d) $ins->execute([$p['id'], $r['unit']['id'], $d, $b['id'], now()]);
            $line = $price['rooms'][$i];
            insert('booking_rooms', ['property_id' => $p['id'], 'booking_id' => $b['id'], 'room_type_id' => (int)$r['room_type']['id'], 'unit_id' => (int)$r['unit']['id'],
                'adults' => $r['adults'], 'children' => $r['children'], 'infants' => 0, 'extra_beds' => 0,
                'nightly_rates' => e_json(array_map(fn($n) => $n['rate'], $line['nights'])), 'extras_total' => $line['extras_total'], 'line_total' => $line['line_total'], 'created_at' => now()]);
        }
        // The promotion follows the new price; it stays 'used' because the booking is confirmed.
        q('DELETE FROM promotion_uses WHERE property_id = ? AND booking_id = ?', [$p['id'], $b['id']]);
        foreach ($price['discounts'] as $d) insert('promotion_uses', ['property_id' => $p['id'], 'promotion_id' => $d['id'], 'booking_id' => $b['id'],
            'email' => mb_strtolower((string)$b['guest_email']), 'discount' => $d['amount'], 'status' => 'used', 'created_at' => now()]);
        $deposit = min(to_cents($b['deposit_due']), to_cents($total));
        update_where('bookings', ['check_in' => $stay['check_in'], 'check_out' => $stay['check_out'], 'nights' => $stay['nights'], 'adults' => $stay['adults'],
            'children' => $stay['children'], 'discount' => $price['discount'], 'subtotal' => $price['subtotal'], 'service_charge' => $price['service_charge'],
            'vat' => $price['vat'], 'taxes' => from_cents(to_cents($price['service_charge']) + to_cents($price['vat'])), 'total' => $total,
            'deposit_due' => from_cents($deposit), 'balance_due' => from_cents(to_cents($total) - $deposit),
            'payment_status' => payment_status_for($b['amount_paid'], from_cents($deposit), $total), 'price_breakdown' => e_json($pb),
            'override_reason' => $override ?? ($b['override_reason'] && str_starts_with((string)$b['override_reason'], 'Quote') ? null : $b['override_reason']),
            'promo_code' => $price['discounts'] ? $b['promo_code'] : null, 'promotion_id' => $price['discounts'][0]['id'] ?? null, 'updated_at' => now()],
            'id = ? AND property_id = ?', [$b['id'], $p['id']]);
        $after = booking_change_snapshot(row('SELECT * FROM bookings WHERE id = ?', [$b['id']]));
        insert('booking_revisions', ['property_id' => $p['id'], 'booking_id' => $b['id'], 'source' => empty($o['request_id']) ? ($o['by'] ?? 'staff') : 'guest',
            'request_id' => $o['request_id'] ?? null, 'changed_by' => $o['user_id'] ?? null, 'before_json' => e_json($before), 'after_json' => e_json($after),
            'old_total' => $before['total'], 'new_total' => $after['total'], 'reason' => $override, 'created_at' => now()]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e->getCode() === '23000' && str_contains($e->getMessage(), 'uq_availability_unit_date')) return [null, 'Those nights were just taken. Nothing was changed.'];
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $new = reload_booking($b);
    stats_refresh_booking($b);
    stats_refresh_booking($new);
    log_activity('booking.changed', ['property_id' => (int)$p['id'], 'user_id' => $o['user_id'] ?? null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'],
        'meta' => ['reference' => $b['reference'], 'before' => $before, 'after' => $after, 'reason' => $override]]);
    if (!empty($o['notify'])) queue_guest_email($new, 'changed');
    return [$new, null];
}

function booking_change_snapshot(array $b): array
{
    $rooms = rows('SELECT rt.name, u.name AS unit FROM booking_rooms br JOIN room_types rt ON rt.id = br.room_type_id AND rt.property_id = br.property_id
        LEFT JOIN units u ON u.id = br.unit_id AND u.property_id = br.property_id WHERE br.property_id = ? AND br.booking_id = ? ORDER BY br.id', [$b['property_id'], $b['id']]);
    return ['check_in' => $b['check_in'], 'check_out' => $b['check_out'], 'adults' => (int)$b['adults'], 'children' => (int)$b['children'],
        'rooms' => implode(', ', array_map(fn($r) => $r['name'] . ($r['unit'] ? ' (' . $r['unit'] . ')' : ''), $rooms)), 'total' => $b['total']];
}

/* ---------- Guest requests ---------- */

/** Can the guest ask to change this booking now? Before check-in only, one open request at a time, at most 5 in all. */
function guest_change_allowed(array $p, array $b): bool
{
    if ($b['status'] !== 'confirmed' || $b['source'] === 'ota' || $b['check_in'] <= property_today($p) || !feature_on('guest_change_requests', (int)$p['id'])) return false;
    return (int)val('SELECT COUNT(*) FROM booking_change_requests WHERE property_id = ? AND booking_id = ?', [$p['id'], $b['id']]) < 5;
}

function open_change_request(array $b): ?array
{
    return row("SELECT * FROM booking_change_requests WHERE property_id = ? AND booking_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1", [$b['property_id'], $b['id']]) ?: null;
}

/** The guest asks for new dates or guests (same room types). Nothing is reserved; the owner approves. Returns [request id or null, errors]. */
function create_change_request(array $p, array $b, array $in): array
{
    if (!guest_change_allowed($p, $b)) return [null, ['check_in' => 'This booking can\'t be changed online. Please contact us.']];
    if (open_change_request($b)) return [null, ['check_in' => 'You already asked for a change. Please wait for the answer.']];
    [$stay, $e] = booking_change_input($p, $b, $in, false);
    $msg = trim((string)($in['message'] ?? ''));
    if (mb_strlen($msg) > 1000) $e['message'] = 'Keep the message under 1000 characters.';
    if ($stay && $stay['check_in'] === $b['check_in'] && $stay['check_out'] === $b['check_out'] && $stay['adults'] === (int)$b['adults'] && $stay['children'] === (int)$b['children']) $e['check_in'] = 'Choose new dates or a new number of guests.';
    if ($e) return [null, $e];
    [$preview, $err] = booking_change_preview($p, $b, $stay, false);
    if (!$preview) return [null, ['check_in' => $err]];
    $id = insert('booking_change_requests', ['property_id' => $p['id'], 'booking_id' => $b['id'], 'check_in' => $stay['check_in'], 'check_out' => $stay['check_out'],
        'adults' => $stay['adults'], 'children' => $stay['children'], 'message' => $msg ?: null, 'quoted_total' => $preview['new_total'], 'status' => 'pending', 'created_at' => now()]);
    log_activity('booking.change_requested', ['property_id' => (int)$p['id'], 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'],
        'meta' => ['reference' => $b['reference'], 'check_in' => $stay['check_in'], 'check_out' => $stay['check_out']]]);
    queue_owner_email($b, 'change_request');
    return [$id, []];
}

/** Staff answer a guest's request. Approving applies it now (availability and price checked again). Returns [booking, error]. */
function decide_change_request(array $p, array $b, array $req, bool $approve, ?string $reason, int $userId): array
{
    if ($req['status'] !== 'pending') return [$b, 'This request was already answered.'];
    if ($approve) {
        $stay = ['check_in' => $req['check_in'], 'check_out' => $req['check_out'], 'nights' => count(date_range($req['check_in'], $req['check_out'])),
            'adults' => (int)$req['adults'], 'children' => (int)$req['children'], 'selection' => booking_selection($b)];
        [$new, $err] = apply_booking_change($p, $b, $stay, ['by' => 'staff', 'user_id' => $userId, 'request_id' => (int)$req['id'], 'notify' => true]);
        if (!$new) return [$b, $err];
        $b = $new;
    }
    update_where('booking_change_requests', ['status' => $approve ? 'approved' : 'declined', 'decided_by' => $userId, 'decided_at' => now(),
        'decline_reason' => $approve ? null : ($reason ? mb_substr($reason, 0, 255) : null)], 'id = ? AND property_id = ?', [$req['id'], $p['id']]);
    if (!$approve) {
        log_activity('booking.change_declined', ['property_id' => (int)$p['id'], 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference'], 'reason' => $reason]]);
        queue_guest_email($b, 'change_declined');
    }
    return [$b, null];
}
