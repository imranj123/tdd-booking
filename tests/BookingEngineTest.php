<?php
declare(strict_types=1);

// Availability, pricing, holds, hold expiry and references.

function engine_fixture(array $propertyOverrides = []): array
{
    $p = make_property($propertyOverrides);
    $rt = make_room_type($p, 'Garden');
    return [$p, row('SELECT * FROM room_types WHERE id = ?', [$rt]), make_unit($p, $rt, 'Garden 1')];
}

function free_count(array $p, int $rtId, string $in, string $out): int { return free_unit_count((int)$p['id'], $rtId, $in, $out); }

function srch(string $in, string $out, int $a = 2, int $c = 0): array
{
    return ['check_in' => $in, 'check_out' => $out, 'nights' => count(date_range($in, $out)), 'adults' => $a, 'children' => $c];
}

function guest(): array { return ['name' => 'Ana Perera', 'email' => 'ana@example.com', 'phone' => '+94 771234567', 'country' => 'Sri Lanka']; }

/* ---------- Availability ---------- */

function test_overlapping_stays_clash_but_back_to_back_is_fine(): void
{
    [$p, $rt, $u] = engine_fixture();
    make_booking($p, (int)$rt['id'], $u, '2030-01-10', '2030-01-12');
    assert_eq(0, free_count($p, (int)$rt['id'], '2030-01-11', '2030-01-13'), 'overlap');
    assert_eq(0, free_count($p, (int)$rt['id'], '2030-01-09', '2030-01-11'), 'overlap at start');
    assert_eq(1, free_count($p, (int)$rt['id'], '2030-01-12', '2030-01-14'), 'check-in on the check-out day');
    assert_eq(1, free_count($p, (int)$rt['id'], '2030-01-08', '2030-01-10'), 'check-out on the check-in day');
}

function test_blocks_and_unit_status_make_a_unit_unavailable(): void
{
    [$p, $rt, $u] = engine_fixture();
    $u2 = make_unit($p, (int)$rt['id'], 'Garden 2', 'maintenance');
    make_unit($p, (int)$rt['id'], 'Garden 3', 'inactive');
    assert_eq(1, free_count($p, (int)$rt['id'], '2030-02-01', '2030-02-03'), 'maintenance and inactive units never count');
    block_dates((int)$p['id'], [$u], '2030-02-02', '2030-02-02', 'owner_block', null);
    assert_eq(0, free_count($p, (int)$rt['id'], '2030-02-01', '2030-02-03'));
    assert_eq(1, free_count($p, (int)$rt['id'], '2030-02-03', '2030-02-05'));
}

function test_expired_holds_count_as_free(): void
{
    [$p, $rt, $u] = engine_fixture();
    make_booking($p, (int)$rt['id'], $u, '2030-03-01', '2030-03-03', 'pending', date('Y-m-d H:i:s', time() - 1));
    assert_eq(1, free_count($p, (int)$rt['id'], '2030-03-01', '2030-03-03'), 'expired');
    $u2 = make_unit($p, (int)$rt['id'], 'Garden 2');
    make_booking($p, (int)$rt['id'], $u2, '2030-03-01', '2030-03-03', 'pending', date('Y-m-d H:i:s', time() + 600));
    assert_eq(1, free_count($p, (int)$rt['id'], '2030-03-01', '2030-03-03'), 'live hold blocks its unit');
}

function test_whole_property_room_type_blocks_both_ways(): void
{
    [$p, $garden, $g1] = engine_fixture();
    $g2 = make_unit($p, (int)$garden['id'], 'Garden 2');
    $villa = make_room_type($p, 'Entire Villa');
    q('UPDATE room_types SET includes_all_rooms = 1 WHERE id = ?', [$villa]);
    $v1 = make_unit($p, $villa, 'Entire Villa');
    assert_eq(1, free_count($p, $villa, '2030-04-01', '2030-04-03'));
    make_booking($p, (int)$garden['id'], $g1, '2030-04-02', '2030-04-03');
    assert_eq(0, free_count($p, $villa, '2030-04-01', '2030-04-03'), 'one room booked → villa unavailable');
    assert_eq(1, free_count($p, (int)$garden['id'], '2030-04-01', '2030-04-03'), 'other garden room still free');
    make_booking($p, $villa, $v1, '2030-05-01', '2030-05-04');
    assert_eq(0, free_count($p, (int)$garden['id'], '2030-05-03', '2030-05-05'), 'villa booked → rooms unavailable');
    q("UPDATE units SET status = 'maintenance' WHERE id = ?", [$g2]);
    assert_eq(0, free_count($p, $villa, '2030-06-01', '2030-06-02'), 'a room in maintenance → villa unavailable');
}

function test_search_validation(): void
{
    $p = make_property();
    $t = property_today($p);
    [, $e] = validate_search($p, ['check_in' => date('Y-m-d', strtotime("$t -1 day")), 'check_out' => $t]);
    assert_true(isset($e['check_in']), 'past');
    [, $e] = validate_search($p, ['check_in' => $t, 'check_out' => $t]);
    assert_true(isset($e['check_out']), 'same day');
    [, $e] = validate_search($p, ['check_in' => $t, 'check_out' => date('Y-m-d', strtotime("$t +31 days"))]);
    assert_true(isset($e['check_out']), '31 nights');
    [, $e] = validate_search($p, ['check_in' => date('Y-m-d', strtotime("$t +19 months")), 'check_out' => date('Y-m-d', strtotime("$t +19 months +2 days"))]);
    assert_true(isset($e['check_in']), 'beyond 18 months');
    [$s, $e] = validate_search($p, ['check_in' => $t, 'check_out' => date('Y-m-d', strtotime("$t +30 days")), 'adults' => '2', 'children' => '1']);
    assert_eq([], $e);
    assert_eq(30, $s['nights']);
}

function test_guest_allocation_across_rooms(): void
{
    $rt = ['id' => 1, 'max_adults' => 2, 'max_children' => 1, 'max_occupancy' => 3];
    assert_eq([[2, 1], [2, 0], [1, 0]], allocate_guests($rt, 3, 5, 1));
    assert_eq(null, allocate_guests($rt, 2, 5, 0), '5 adults in 2 rooms of 2');
    assert_eq(null, allocate_guests($rt, 2, 1, 0), 'each room needs an adult');
}

/* ---------- Pricing ---------- */

function test_price_across_season_boundary_and_weekend(): void
{
    [$p, $rt] = engine_fixture(); // base 10000
    make_season($p, (int)$rt['id'], '2030-01-04', '2030-01-10', '15000.00', '20000.00'); // 2030-01-04 = Friday
    $r = price_room($p, $rt, '2030-01-02', '2030-01-06', 2, 0);
    assert_eq(['2030-01-02' => '10000.00', '2030-01-03' => '10000.00', '2030-01-04' => '20000.00', '2030-01-05' => '20000.00'], array_map(fn($n) => $n['rate'], $r['nights']));
    assert_eq('60000.00', $r['line_total']);
}

function test_extra_guest_charges_above_base_occupancy(): void
{
    [$p, $rt] = engine_fixture();
    q("UPDATE room_types SET base_occupancy = 2, max_occupancy = 4, max_adults = 3, max_children = 2, extra_adult_rate = '2000.00', extra_child_rate = '1000.00' WHERE id = ?", [$rt['id']]);
    $rt = row('SELECT * FROM room_types WHERE id = ?', [$rt['id']]);
    $r = price_room($p, $rt, '2030-01-14', '2030-01-16', 3, 1);
    assert_eq(1, $r['extra_adults']);
    assert_eq(1, $r['extra_children']);
    assert_eq('6000.00', $r['extras_total']);
    assert_eq('26000.00', $r['line_total']);
    assert_eq('0.00', price_room($p, $rt, '2030-01-14', '2030-01-16', 1, 1)['extras_total'], 'child fills the base occupancy');
}

function test_service_charge_then_vat_and_deposit_types(): void
{
    [$p, $rt] = engine_fixture(['service_charge_percent' => '10.00', 'vat_percent' => '18.00', 'deposit_type' => 'percent', 'deposit_percent' => '30.00']);
    q("UPDATE room_types SET base_rate = '50000.00' WHERE id = ?", [$rt['id']]);
    $rt = row('SELECT * FROM room_types WHERE id = ?', [$rt['id']]);
    $b = price_booking($p, '2030-01-14', '2030-01-16', [['room_type' => $rt, 'adults' => 2, 'children' => 0]]);
    assert_eq('100000.00', $b['subtotal']);
    assert_eq('10000.00', $b['service_charge']);
    assert_eq('19800.00', $b['vat'], 'VAT on subtotal + service charge');
    assert_eq('129800.00', $b['total']);
    assert_eq('38940.00', $b['deposit_due']);
    assert_eq('90860.00', $b['balance_due']);
    $p['deposit_type'] = 'none';
    assert_eq('0.00', price_booking($p, '2030-01-14', '2030-01-16', [['room_type' => $rt, 'adults' => 2, 'children' => 0]])['deposit_due']);
    $p['deposit_type'] = 'full';
    $full = price_booking($p, '2030-01-14', '2030-01-16', [['room_type' => $rt, 'adults' => 2, 'children' => 0]]);
    assert_eq('129800.00', $full['deposit_due']);
    assert_eq('0.00', $full['balance_due']);
}

function test_rounding_happens_on_line_totals_only(): void
{
    [$p, $rt] = engine_fixture(['service_charge_percent' => '10.00', 'vat_percent' => '18.00', 'deposit_type' => 'percent', 'deposit_percent' => '30.00']);
    q("UPDATE room_types SET base_rate = '333.33' WHERE id = ?", [$rt['id']]);
    $rt = row('SELECT * FROM room_types WHERE id = ?', [$rt['id']]);
    $b = price_booking($p, '2030-01-14', '2030-01-15', [['room_type' => $rt, 'adults' => 2, 'children' => 0]]);
    assert_eq('33.33', $b['service_charge']);   // 33.333
    assert_eq('66.00', $b['vat']);              // 366.66 × 18% = 65.9988
    assert_eq('432.66', $b['total']);
    assert_eq('129.80', $b['deposit_due']);     // 129.798
    assert_eq('302.86', $b['balance_due']);
    assert_eq(1234567, to_cents('12345.67'));
    assert_eq('0.05', from_cents(5));
}

/* ---------- Holds ---------- */

function test_hold_creates_pending_booking_and_hold_rows(): void
{
    [$p, $rt, $u] = engine_fixture(['code' => 'SHV']);
    $b = create_hold($p, srch('2030-07-01', '2030-07-04'), [(int)$rt['id'] => 1], guest());
    assert_eq('pending', $b['status']);
    assert_eq('unpaid', $b['payment_status']);
    assert_true((bool)preg_match('/^SHV-\d{4}-[A-Z2-9]{4}$/', $b['reference']), 'reference format');
    assert_eq(48, strlen($b['manage_token']));
    assert_eq('30000.00', $b['total']);
    $rows = rows('SELECT * FROM availability_blocks WHERE booking_id = ?', [$b['id']]);
    assert_eq(3, count($rows));
    assert_eq('booking_hold', $rows[0]['reason']);
    $br = row('SELECT * FROM booking_rooms WHERE booking_id = ?', [$b['id']]);
    assert_eq($u, (int)$br['unit_id']);
    assert_eq(['2030-07-01' => '10000.00', '2030-07-02' => '10000.00', '2030-07-03' => '10000.00'], json_decode($br['nightly_rates'], true));
    assert_eq('30000.00', json_decode($b['price_breakdown'], true)['total']);
}

function test_second_hold_for_the_last_unit_fails(): void
{
    [$p, $rt] = engine_fixture();
    create_hold($p, srch('2030-07-01', '2030-07-03'), [(int)$rt['id'] => 1], guest());
    assert_throws(fn() => create_hold($p, srch('2030-07-02', '2030-07-05'), [(int)$rt['id'] => 1], guest()));
    assert_eq(1, (int)val('SELECT COUNT(*) FROM bookings'));
}

function test_simultaneous_holds_only_one_wins(): void
{
    // Simulates another guest's hold landing between our availability check and our insert.
    [$p, $rt, $u] = engine_fixture();
    // The other guest uses its own database connection, so its rows commit on their own.
    $GLOBALS['__before_hold_insert'] = function () use ($p, $u) {
        unset($GLOBALS['__before_hold_insert']);
        $other = new PDO('mysql:host=' . env('DB_HOST', 'localhost') . ';port=' . env('DB_PORT', '3306') . ';dbname=' . env('DB_NAME') . ';charset=utf8mb4',
            (string)env('DB_USER', ''), (string)env('DB_PASS', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $other->exec('SET FOREIGN_KEY_CHECKS = 0'); // don't wait on our open transaction's property lock
        $st = $other->prepare("INSERT INTO availability_blocks (property_id, unit_id, date, reason, hold_expires_at, created_at) VALUES (?, ?, ?, 'booking_hold', ?, NOW())");
        foreach (['2030-08-01', '2030-08-02'] as $d) $st->execute([$p['id'], $u, $d, date('Y-m-d H:i:s', time() + 900)]);
    };
    $msg = '';
    try { create_hold($p, srch('2030-08-01', '2030-08-03'), [(int)$rt['id'] => 1], guest()); } catch (HoldConflict $e) { $msg = $e->getMessage(); }
    unset($GLOBALS['__before_hold_insert']);
    assert_contains('just booked by someone else', $msg);
    assert_eq(0, (int)val("SELECT COUNT(*) FROM bookings WHERE guest_email = 'ana@example.com'"), 'our booking was rolled back');
    assert_eq(2, (int)val('SELECT COUNT(*) FROM availability_blocks WHERE unit_id = ?', [$u]), 'only the winner holds the nights');
}

function test_hold_rejects_villa_combined_with_rooms_and_min_stay(): void
{
    [$p, $garden] = engine_fixture();
    $villa = make_room_type($p, 'Villa');
    q('UPDATE room_types SET includes_all_rooms = 1, max_adults = 8, max_occupancy = 8 WHERE id = ?', [$villa]);
    make_unit($p, $villa, 'Villa');
    assert_throws(fn() => create_hold($p, srch('2030-09-01', '2030-09-03'), [$villa => 1, (int)$garden['id'] => 1], guest()));
    make_season($p, (int)$garden['id'], '2030-09-01', '2030-09-30', '12000.00', null, 3);
    assert_throws(fn() => create_hold($p, srch('2030-09-01', '2030-09-03'), [(int)$garden['id'] => 1], guest()), 'min stay');
    assert_eq(0, (int)val('SELECT COUNT(*) FROM bookings'));
}

function test_expired_hold_is_reused_by_a_new_hold(): void
{
    [$p, $rt, $u] = engine_fixture();
    make_booking($p, (int)$rt['id'], $u, '2030-10-01', '2030-10-03', 'pending', date('Y-m-d H:i:s', time() - 60));
    $b = create_hold($p, srch('2030-10-01', '2030-10-03'), [(int)$rt['id'] => 1], guest());
    assert_eq(2, (int)val('SELECT COUNT(*) FROM availability_blocks WHERE booking_id = ?', [$b['id']]));
}

function test_expire_holds_job(): void
{
    [$p, $rt, $u] = engine_fixture();
    $u2 = make_unit($p, (int)$rt['id'], 'Garden 2');
    $old = make_booking($p, (int)$rt['id'], $u, '2030-11-01', '2030-11-03', 'pending', date('Y-m-d H:i:s', time() - 60));
    q('UPDATE bookings SET hold_expires_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 60), $old]);
    $live = make_booking($p, (int)$rt['id'], $u2, '2030-11-01', '2030-11-03', 'pending', date('Y-m-d H:i:s', time() + 600));
    q('UPDATE bookings SET hold_expires_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() + 600), $live]);
    $r = expire_holds();
    assert_eq(2, $r['rows']);
    assert_eq(1, $r['bookings']);
    assert_eq('expired', val('SELECT status FROM bookings WHERE id = ?', [$old]));
    assert_eq('pending', val('SELECT status FROM bookings WHERE id = ?', [$live]));
    assert_eq(0, (int)val('SELECT COUNT(*) FROM availability_blocks WHERE booking_id = ?', [$old]));
    assert_eq(2, (int)val('SELECT COUNT(*) FROM availability_blocks WHERE booking_id = ?', [$live]));
    assert_eq(['rows' => 0, 'bookings' => 0], expire_holds(), 'running again does nothing');
}

function test_expire_endpoint_needs_system_key(): void
{
    assert_status(404, http('POST', '/_system/expire-holds', []));
}

/* ---------- References ---------- */

function test_reference_format_and_uniqueness(): void
{
    $p = make_property(['code' => 'SHV']);
    $seen = [];
    for ($i = 0; $i < 300; $i++) {
        $r = new_booking_reference($p);
        assert_true(is_valid_reference($r), "valid: $r");
        assert_eq(0, preg_match('/[01OIL]/', substr($r, 9)), "no ambiguous characters: $r");
        $seen[$r] = true;
    }
    assert_true(count($seen) > 295, 'practically unique');
    assert_eq('SHV-' . date('ym') . '-', substr(new_booking_reference($p), 0, 9));
    assert_eq('GOL', property_code(['code' => null, 'slug' => 'golden-sands']));
}

function test_reference_skips_an_existing_one(): void
{
    [$p, $rt, $u] = engine_fixture(['code' => 'ABC']);
    $b = create_hold($p, srch('2030-12-01', '2030-12-02'), [(int)$rt['id'] => 1], guest());
    assert_eq(1, (int)val('SELECT COUNT(*) FROM bookings WHERE reference = ?', [$b['reference']]));
}
