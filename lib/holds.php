<?php
declare(strict_types=1);

// Holds and booking references.
// A hold = a pending booking + one availability_blocks row (booking_hold) per unit-night, valid for HOLD_MINUTES.
// UNIQUE (unit_id, date) makes a double booking impossible even if two guests submit at the same moment;
// the property row lock also serialises holds per property so the whole-property (Entire Villa) rule holds.

const HOLD_MINUTES = 15;
const REF_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // no 0/O, 1/I/L

class HoldConflict extends RuntimeException {}

function property_code(array $property): string
{
    $c = strtoupper((string)($property['code'] ?? ''));
    if (preg_match('/^[A-Z]{3,4}$/', $c)) return $c;
    $c = strtoupper((string)preg_replace('/[^a-z]/i', '', (string)$property['slug']));
    return str_pad(substr($c, 0, 3), 3, 'X');
}

function random_ref_chars(int $n): string
{
    $s = '';
    for ($i = 0; $i < $n; $i++) $s .= REF_ALPHABET[random_int(0, strlen(REF_ALPHABET) - 1)];
    return $s;
}

// {CODE}-{YYMM}-{4 chars}, e.g. SHV-2612-K7QM. Unique across all bookings.
function new_booking_reference(array $property): string
{
    $prefix = property_code($property) . '-' . date('ym') . '-';
    for ($i = 0; $i < 20; $i++) {
        $ref = $prefix . random_ref_chars(4);
        if (!val('SELECT id FROM bookings WHERE reference = ?', [$ref])) return $ref;
    }
    return $prefix . random_ref_chars(6);
}

function is_valid_reference(string $ref): bool
{
    return (bool)preg_match('/^[A-Z]{3,4}-\d{4}-[' . REF_ALPHABET . ']{4,6}$/', $ref);
}

/**
 * Creates a pending booking with a 15-minute hold, all in one transaction.
 * $selection = [room_type_id => qty]; $guest = name, email, phone, country, special_requests.
 * Returns the booking row. Throws HoldConflict (with a guest-facing message) when it can't be held.
 */
function create_hold(array $property, array $search, array $selection, array $guest, string $source = 'website'): array
{
    $pid = (int)$property['id'];
    $selection = array_filter(array_map('intval', $selection), fn($q) => $q > 0);
    if (!$selection) throw new HoldConflict('Choose at least one room.');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Serialise holds for this property (whole-property rule spans several units).
        $property = row('SELECT * FROM properties WHERE id = ? FOR UPDATE', [$pid]);

        // 1. Recalculate availability and price inside the transaction.
        $types = [];
        foreach (rows('SELECT * FROM room_types WHERE property_id = ? AND is_active = 1', [$pid]) as $t) $types[(int)$t['id']] = $t;
        foreach ($selection as $rtId => $q) if (!isset($types[$rtId])) throw new HoldConflict('That room is no longer available. Please choose again.');
        $wholeChosen = array_filter(array_keys($selection), fn($id) => $types[$id]['includes_all_rooms']);
        if ($wholeChosen && (count($selection) > 1 || array_sum($selection) > 1)) throw new HoldConflict($types[reset($wholeChosen)]['name'] . ' already includes every room, so book it on its own.');

        $free = free_units_by_type($pid, $search['check_in'], $search['check_out']);
        $picked = [];
        foreach ($selection as $rtId => $q) {
            if (count($free[$rtId] ?? []) < $q) throw new HoldConflict('Sorry, ' . $types[$rtId]['name'] . ' was just booked by someone else. Please choose again.');
            $min = min_nights($property, $types[$rtId], $search['check_in']);
            if ($search['nights'] < $min) throw new HoldConflict($types[$rtId]['name'] . " needs a stay of at least $min nights from this date.");
            $picked[$rtId] = array_slice($free[$rtId], 0, $q);
        }
        $alloc = allocate_selection($types, $selection, $search['adults'], $search['children']);
        if (!$alloc) throw new HoldConflict('These rooms can\'t fit ' . $search['adults'] . ' adults and ' . $search['children'] . ' children. Add a room or choose a bigger one.');

        $rooms = [];
        foreach ($alloc as $rtId => $list) foreach ($list as $i => [$a, $c]) $rooms[] = ['room_type' => $types[$rtId], 'adults' => $a, 'children' => $c, 'unit' => $picked[$rtId][$i]];
        $price = price_booking($property, $search['check_in'], $search['check_out'], $rooms);

        // 2. Create the booking (pending, unpaid).
        $commission = val('SELECT pl.commission_percent FROM plans pl WHERE pl.id = ?', [$property['plan_id'] ?? 0]);
        $expires = date('Y-m-d H:i:s', time() + HOLD_MINUTES * 60);
        $bookingId = insert('bookings', [
            'property_id' => $pid, 'reference' => new_booking_reference($property), 'manage_token' => random_token(24),
            'source' => $source, 'status' => 'pending', 'payment_status' => 'unpaid',
            'check_in' => $search['check_in'], 'check_out' => $search['check_out'], 'nights' => $search['nights'],
            'adults' => $search['adults'], 'children' => $search['children'],
            'guest_name' => $guest['name'], 'guest_email' => $guest['email'], 'guest_phone' => $guest['phone'],
            'guest_country' => $guest['country'] ?? null, 'special_requests' => $guest['special_requests'] ?? null,
            'subtotal' => $price['subtotal'], 'service_charge' => $price['service_charge'], 'vat' => $price['vat'],
            'taxes' => from_cents(to_cents($price['service_charge']) + to_cents($price['vat'])),
            'total' => $price['total'], 'currency' => $price['currency'], 'deposit_due' => $price['deposit_due'], 'balance_due' => $price['balance_due'],
            'commission_rate_snapshot' => $commission === false ? null : $commission,
            'price_breakdown' => e_json($price), 'hold_expires_at' => $expires, 'terms_accepted_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // 3. Hold every unit-night. Expired holds on these nights are cleared first.
        $ins = $pdo->prepare('INSERT INTO availability_blocks (property_id, unit_id, date, reason, booking_id, hold_expires_at, created_at) VALUES (?, ?, ?, \'booking_hold\', ?, ?, ?)');
        $nights = date_range($search['check_in'], $search['check_out']);
        if (isset($GLOBALS['__before_hold_insert'])) ($GLOBALS['__before_hold_insert'])($rooms); // test hook: simulate a race
        foreach ($rooms as $i => $r) {
            $uid = (int)$r['unit']['id'];
            q("DELETE FROM availability_blocks WHERE property_id = ? AND unit_id = ? AND date >= ? AND date < ? AND reason = 'booking_hold' AND hold_expires_at <= ?",
                [$pid, $uid, $search['check_in'], $search['check_out'], now()]);
            foreach ($nights as $d) $ins->execute([$pid, $uid, $d, $bookingId, $expires, now()]);
            $line = $price['rooms'][$i];
            insert('booking_rooms', ['property_id' => $pid, 'booking_id' => $bookingId, 'room_type_id' => (int)$r['room_type']['id'], 'unit_id' => $uid,
                'adults' => $r['adults'], 'children' => $r['children'],
                'nightly_rates' => e_json(array_map(fn($n) => $n['rate'], $line['nights'])), 'extras_total' => $line['extras_total'],
                'line_total' => $line['line_total'], 'created_at' => now()]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e->getCode() === '23000' && str_contains($e->getMessage(), 'uq_availability_unit_date')) {
            throw new HoldConflict('Sorry, those dates were just booked by someone else. Please choose again.');
        }
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $b = row('SELECT * FROM bookings WHERE id = ?', [$bookingId]);
    log_activity('booking.held', ['property_id' => $pid, 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => $bookingId,
        'meta' => ['reference' => $b['reference'], 'total' => $b['total'], 'check_in' => $b['check_in'], 'check_out' => $b['check_out'], 'source' => $source]]);
    return $b;
}

/**
 * Scheduled job (every 5 minutes): deletes expired hold rows and marks unpaid pending bookings whose hold ran out as expired.
 * Returns ['rows' => deleted block rows, 'bookings' => bookings expired].
 */
function expire_holds(): array
{
    $now = now();
    $expired = rows("SELECT id, property_id, reference FROM bookings WHERE status = 'pending' AND payment_status = 'unpaid' AND hold_expires_at IS NOT NULL AND hold_expires_at <= ?", [$now]);
    $deleted = q("DELETE FROM availability_blocks WHERE reason = 'booking_hold' AND hold_expires_at IS NOT NULL AND hold_expires_at <= ?", [$now])->rowCount();
    foreach ($expired as $b) {
        $n = q("UPDATE bookings SET status = 'expired' WHERE id = ? AND property_id = ? AND status = 'pending' AND payment_status = 'unpaid'", [$b['id'], $b['property_id']])->rowCount();
        if ($n) log_activity('booking.expired', ['property_id' => (int)$b['property_id'], 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference']]]);
    }
    return ['rows' => $deleted, 'bookings' => count($expired)];
}
