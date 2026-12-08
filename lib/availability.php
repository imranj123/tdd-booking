<?php
declare(strict_types=1);

// Availability engine. A unit is free for a stay [check_in, check_out) when:
//  - it is active and its room type is active,
//  - it has no live availability_blocks row on any night of the stay (expired holds don't count),
//  - whole-property rule: a unit of an "includes all rooms" type (Entire Villa) also needs every other
//    non-inactive unit free and none in maintenance; any other unit needs every whole-property unit free.
// The check-out day is never part of the stay, so back-to-back bookings work.

const MAX_STAY_NIGHTS = 30;
const BOOKING_WINDOW_MONTHS = 18;

function property_today(array $property): string
{
    try { $tz = new DateTimeZone($property['timezone'] ?: 'Asia/Colombo'); } catch (Throwable) { $tz = new DateTimeZone('Asia/Colombo'); }
    return (new DateTimeImmutable('now', $tz))->format('Y-m-d');
}

// Validates a guest search. Returns [search, errors]. search = check_in, check_out, nights, adults, children.
function validate_search(array $property, array $in): array
{
    $ci = trim((string)($in['check_in'] ?? ''));
    $co = trim((string)($in['check_out'] ?? ''));
    $adults = filter_var($in['adults'] ?? '2', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
    $children = filter_var(($in['children'] ?? '') === '' ? '0' : $in['children'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 50]]);
    $errors = [];
    $today = property_today($property);
    if (!valid_date($ci)) $errors['check_in'] = 'Choose a check-in date.';
    elseif ($ci < $today) $errors['check_in'] = 'Check-in can\'t be in the past.';
    elseif ($ci > date('Y-m-d', strtotime($today . ' +' . BOOKING_WINDOW_MONTHS . ' months'))) $errors['check_in'] = 'You can book up to ' . BOOKING_WINDOW_MONTHS . ' months ahead.';
    if (!valid_date($co)) $errors['check_out'] = 'Choose a check-out date.';
    elseif (!isset($errors['check_in']) && $co <= $ci) $errors['check_out'] = 'Check-out must be after check-in.';
    elseif (!isset($errors['check_in']) && count(date_range($ci, $co)) > MAX_STAY_NIGHTS) $errors['check_out'] = 'Stays can be up to ' . MAX_STAY_NIGHTS . ' nights. Contact us for longer stays.';
    if ($adults === false) $errors['adults'] = 'Choose 1 to 50 adults.';
    if ($children === false) $errors['children'] = 'Choose 0 to 50 children.';
    if ($errors) return [null, $errors];
    // Child ages (if given): infants (≤ infant_max_age) are free, children (≤ child_max_age) pay the child rate, older count as adults.
    $infants = 0;
    $ages = null;
    $kids = (int)$children;
    $grown = 0;
    if ($kids > 0 && isset($in['ages']) && is_array($in['ages'])) {
        $ages = array_slice(array_values($in['ages']), 0, $kids);
        if (count($ages) < $kids || array_filter($ages, fn($a) => !is_numeric($a) || (int)$a < 0 || (int)$a > 17)) return [null, ['ages' => 'Choose the age of each child.']];
        $ages = array_map('intval', $ages);
        $kids = 0;
        foreach ($ages as $a) {
            if ($a <= (int)($property['infant_max_age'] ?? 5)) $infants++;
            elseif ($a <= (int)($property['child_max_age'] ?? 11)) $kids++;
            else $grown++;
        }
    }
    $query = ['check_in' => $ci, 'check_out' => $co, 'adults' => (int)$adults, 'children' => (int)$children] + ($ages !== null ? ['ages' => $ages] : []);
    // When infants count toward occupancy they take a child place in the room (still free); otherwise they don't need a place.
    $counted = !empty($property['infants_count_occupancy']);
    return [['check_in' => $ci, 'check_out' => $co, 'nights' => count(date_range($ci, $co)), 'adults' => (int)$adults + $grown, 'children' => $kids + ($counted ? $infants : 0),
        'infants' => $infants, 'infants_in_children' => $counted ? $infants : 0, 'ages' => $ages, 'query' => $query], []];
}

// Unit ids with a live block on any night of [$in, $out).
function busy_unit_ids(int $propertyId, string $in, string $out): array
{
    return array_map('intval', array_column(rows("SELECT DISTINCT unit_id FROM availability_blocks WHERE property_id = ? AND date >= ? AND date < ?
        AND (reason <> 'booking_hold' OR hold_expires_at IS NULL OR hold_expires_at > ?)", [$propertyId, $in, $out, now()]), 'unit_id'));
}

/**
 * Free units per room type for the stay: [room_type_id => [unit rows in pick order]].
 * Pick order: name length then name (so "Room 2" comes before "Room 10").
 */
function free_units_by_type(int $propertyId, string $in, string $out): array
{
    $units = rows("SELECT u.*, rt.includes_all_rooms FROM units u JOIN room_types rt ON rt.id = u.room_type_id AND rt.property_id = u.property_id
                   WHERE u.property_id = ? AND rt.is_active = 1 AND u.status <> 'inactive' ORDER BY CHAR_LENGTH(u.name), u.name, u.id", [$propertyId]);
    $busy = array_flip(busy_unit_ids($propertyId, $in, $out));
    $wholeBusy = false;  // a whole-property unit is booked/blocked
    $otherBusy = false;  // some other unit is booked/blocked or in maintenance
    foreach ($units as $u) {
        $taken = isset($busy[(int)$u['id']]) || $u['status'] === 'maintenance';
        if ($u['includes_all_rooms']) { if ($taken) $wholeBusy = true; }
        elseif ($taken) $otherBusy = true;
    }
    $out_ = [];
    foreach ($units as $u) {
        if ($u['status'] !== 'active' || isset($busy[(int)$u['id']])) continue;
        if ($u['includes_all_rooms'] ? $otherBusy : $wholeBusy) continue;
        $out_[(int)$u['room_type_id']][] = $u;
    }
    return $out_;
}

function free_unit_count(int $propertyId, int $roomTypeId, string $in, string $out): int
{
    return count(free_units_by_type($propertyId, $in, $out)[$roomTypeId] ?? []);
}

/**
 * Spreads the party over $rooms rooms of one type, each room getting at least one adult.
 * Returns [[adults, children], ...] or null when they don't fit.
 */
function allocate_guests(array $roomType, int $rooms, int $adults, int $children): ?array
{
    if ($rooms < 1 || $adults < $rooms) return null;
    $maxA = (int)$roomType['max_adults'];
    $maxC = (int)$roomType['max_children'];
    $maxT = (int)$roomType['max_occupancy'];
    $alloc = array_fill(0, $rooms, [0, 0]);
    for ($i = 0; $i < $adults; $i++) {
        $placed = false;
        for ($k = 0; $k < $rooms; $k++) {
            $r = ($i + $k) % $rooms;
            if ($alloc[$r][0] < $maxA && $alloc[$r][0] + $alloc[$r][1] < $maxT) { $alloc[$r][0]++; $placed = true; break; }
        }
        if (!$placed) return null;
    }
    for ($i = 0; $i < $children; $i++) {
        $placed = false;
        for ($k = 0; $k < $rooms; $k++) {
            $r = ($i + $k) % $rooms;
            if ($alloc[$r][1] < $maxC && $alloc[$r][0] + $alloc[$r][1] < $maxT) { $alloc[$r][1]++; $placed = true; break; }
        }
        if (!$placed) return null;
    }
    return $alloc;
}

/**
 * Spreads the party over a selection of several room types: $selection = [room_type_id => qty].
 * Fills rooms in the order given, each room at least one adult. Returns [room_type_id => [[a, c], ...]] or null.
 */
function allocate_selection(array $roomTypes, array $selection, int $adults, int $children): ?array
{
    $slots = [];
    foreach ($selection as $rtId => $qty) for ($i = 0; $i < $qty; $i++) $slots[] = ['rt' => $roomTypes[$rtId], 'a' => 0, 'c' => 0];
    $n = count($slots);
    if ($n === 0 || $adults < $n) return null;
    foreach ($slots as &$s) $s['a'] = 1;
    unset($s);
    $place = function (string $k, int $count) use (&$slots, $n): bool {
        for ($i = 0; $i < $count; $i++) {
            $best = null;
            for ($j = 0; $j < $n; $j++) {
                $rt = $slots[$j]['rt'];
                $max = $k === 'a' ? (int)$rt['max_adults'] : (int)$rt['max_children'];
                if ($slots[$j][$k] >= $max || $slots[$j]['a'] + $slots[$j]['c'] >= (int)$rt['max_occupancy']) continue;
                // Prefer the room with the most spare space, so guests spread out.
                $spare = (int)$rt['max_occupancy'] - $slots[$j]['a'] - $slots[$j]['c'];
                if ($best === null || $spare > $best[1]) $best = [$j, $spare];
            }
            if ($best === null) return false;
            $slots[$best[0]][$k]++;
        }
        return true;
    };
    foreach ($slots as $s) if ((int)$s['rt']['max_adults'] < 1) return null;
    if (!$place('a', $adults - $n) || !$place('c', $children)) return null;
    $out = [];
    foreach ($slots as $s) $out[(int)$s['rt']['id']][] = [$s['a'], $s['c']];
    return $out;
}

/**
 * Search results: one entry per active room type with units.
 * Each: room_type, free (count), min_nights, available (bool), reason (sold_out | min_stay | too_many_guests | null),
 *       one_room (price for one room with the party fitted in, or null), photos, amenities.
 */
function search_results(array $property, array $search): array
{
    $pid = (int)$property['id'];
    $types = rows("SELECT rt.* FROM room_types rt WHERE rt.property_id = ? AND rt.is_active = 1
                   AND EXISTS (SELECT 1 FROM units u WHERE u.property_id = rt.property_id AND u.room_type_id = rt.id AND u.status = 'active')
                   ORDER BY rt.sort_order, rt.id", [$pid]);
    $free = free_units_by_type($pid, $search['check_in'], $search['check_out']);
    $out = [];
    foreach ($types as $rt) {
        $n = count($free[(int)$rt['id']] ?? []);
        $min = min_nights($property, $rt, $search['check_in']);
        $party = $search['adults'] + $search['children'];
        $reason = null;
        if ($n === 0) $reason = 'sold_out';
        elseif ($search['nights'] < $min) $reason = 'min_stay';
        elseif (!allocate_guests($rt, min($n, $search['adults']), $search['adults'], $search['children'])) $reason = 'too_many_guests';
        // Price one room for as many of the party as fit (adults first).
        $a = min($search['adults'], (int)$rt['max_adults'], (int)$rt['max_occupancy']);
        $c = min($search['children'], (int)$rt['max_children'], (int)$rt['max_occupancy'] - $a);
        $one = price_room($property, $rt, $search['check_in'], $search['check_out'], max(1, $a), max(0, $c));
        $out[] = ['room_type' => $rt, 'free' => $n, 'min_nights' => $min, 'available' => $reason === null, 'reason' => $reason,
            'rooms_needed' => $reason === null ? rooms_needed($rt, $search['adults'], $search['children'], $n) : null,
            'one_room' => $one, 'party_in_one' => [$a, $c], 'fits_one' => $a === $search['adults'] && $c === $search['children'],
            'from' => min(array_column($one['nights'], 'rate'))];
    }
    return $out;
}

// Fewest rooms of this type that hold the party (up to $max), or null.
function rooms_needed(array $rt, int $adults, int $children, int $max): ?int
{
    for ($r = 1; $r <= min($max, $adults); $r++) if (allocate_guests($rt, $r, $adults, $children)) return $r;
    return null;
}

/**
 * Checks a guest's room choice for a search. $qtyIn = [room_type_id => qty] from the browser (never trusted).
 * Returns [selection, rooms (for price_booking), error]. Availability is checked again when the hold is created.
 */
function check_selection(array $property, array $search, $qtyIn): array
{
    $pid = (int)$property['id'];
    $types = [];
    foreach (rows('SELECT * FROM room_types WHERE property_id = ? AND is_active = 1', [$pid]) as $t) $types[(int)$t['id']] = $t;
    $sel = [];
    foreach (is_array($qtyIn) ? $qtyIn : [] as $id => $q) {
        $q = filter_var($q, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 50]]);
        if ($q && isset($types[(int)$id])) $sel[(int)$id] = $q;
    }
    if (!$sel) return [[], [], 'Choose at least one room.'];
    $free = free_units_by_type($pid, $search['check_in'], $search['check_out']);
    foreach ($sel as $id => $q) {
        $t = $types[$id];
        if ($t['includes_all_rooms'] && (count($sel) > 1 || $q > 1)) return [[], [], $t['name'] . ' already includes every room, so book it on its own.'];
        if (count($free[$id] ?? []) < $q) return [[], [], count($free[$id] ?? []) ? "Only " . count($free[$id]) . " × {$t['name']} left for these dates." : "{$t['name']} is sold out for these dates."];
        $min = min_nights($property, $t, $search['check_in']);
        if ($search['nights'] < $min) return [[], [], "{$t['name']} needs a stay of at least $min nights from this date."];
    }
    $alloc = allocate_selection($types, $sel, $search['adults'], $search['children']);
    if (!$alloc) {
        $rooms = array_sum($sel);
        return [[], [], $search['adults'] < $rooms
            ? "Each room needs at least one adult. You chose $rooms rooms for {$search['adults']} adult" . ($search['adults'] === 1 ? '' : 's') . '.'
            : 'These rooms don\'t fit ' . $search['adults'] . ' adults and ' . $search['children'] . ' children. Add a room or choose a bigger one.'];
    }
    $rooms = [];
    foreach ($alloc as $id => $list) foreach ($list as [$a, $c]) $rooms[] = ['room_type' => $types[$id], 'adults' => $a, 'children' => $c];
    return [$sel, $rooms, null];
}
