<?php
declare(strict_types=1);

// Session 6: promotions, age bands and extra guests, extra beds, add-ons and the full pricing order.

function pa_fixture(array $o = []): array
{
    $p = make_property(['slug' => 'pa-stay', 'name' => 'PA Stay', 'code' => 'PAS', 'email' => 'owner@pa.test', 'infant_max_age' => 2, 'child_max_age' => 11] + $o);
    $rt = make_room_type($p, 'Suite');
    q('UPDATE room_types SET max_adults = 4, max_children = 4, max_occupancy = 6, base_occupancy = 2, extra_adult_rate = 3000, extra_child_rate = 1500, extra_bed_max = 1, extra_bed_rate = 2000 WHERE id = ?', [$rt]);
    make_unit($p, $rt, 'S1');
    make_unit($p, $rt, 'S2');
    return [$p, row('SELECT * FROM room_types WHERE id = ?', [$rt])];
}

function pa_promo(array $p, array $o): int
{
    return insert('promotions', $o + ['property_id' => $p['id'], 'kind' => 'code', 'name' => 'Deal', 'discount_type' => 'percent', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
}

function pa_addon(array $p, array $o): int
{
    return insert('addons', $o + ['property_id' => $p['id'], 'name' => 'Extra', 'price' => '1000.00', 'pricing_type' => 'per_booking', 'max_quantity' => 1, 'lead_hours' => 0, 'taxable' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
}

function pa_price(array $p, array $rt, string $in, string $out, array $opts = [], int $a = 2, int $c = 0, int $beds = 0, int $inf = 0): array
{
    $p = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    return price_booking($p, $in, $out, [['room_type' => $rt, 'adults' => $a, 'children' => $c, 'extra_beds' => $beds, 'infants' => $inf]], $opts + ['today' => '2030-01-01']);
}

function pa_in(int $days): string { return add_days(date('Y-m-d'), $days); }

function pa_guest(): array { return ['name' => 'Ana Perera', 'email' => 'ana@example.com', 'phone' => '+94 771234567', 'country' => 'Sri Lanka', 'special_requests' => null]; }

/* ---------- Promotions ---------- */

function test_percent_and_fixed_codes_and_their_limits(): void
{
    [$p, $rt] = pa_fixture();
    pa_promo($p, ['code' => 'TEN', 'value' => '10']);
    pa_promo($p, ['code' => 'MINUS', 'discount_type' => 'fixed', 'value' => '2500', 'min_value' => '25000']);
    pa_promo($p, ['code' => 'JUNE', 'value' => '20', 'stay_from' => '2030-06-01', 'stay_to' => '2030-06-30']);
    pa_promo($p, ['code' => 'OLD', 'value' => '20', 'book_to' => '2029-12-31']);
    pa_promo($p, ['code' => 'LONG', 'value' => '20', 'min_nights' => 5]);
    $r = pa_price($p, $rt, '2030-03-01', '2030-03-04', ['promo_code' => ' ten ']);
    assert_eq('30000.00', $r['rooms_total']);
    assert_eq('3000.00', $r['discount']);
    assert_eq('27000.00', $r['total']);
    assert_eq('2500.00', pa_price($p, $rt, '2030-03-01', '2030-03-04', ['promo_code' => 'MINUS'])['discount']);
    $r = pa_price($p, $rt, '2030-03-01', '2030-03-03', ['promo_code' => 'MINUS']);
    assert_eq('0.00', $r['discount']);
    assert_contains('at least', (string)$r['promo_error']);
    assert_contains('stay dates', (string)pa_price($p, $rt, '2030-03-01', '2030-03-03', ['promo_code' => 'JUNE'])['promo_error']);
    assert_eq('4000.00', pa_price($p, $rt, '2030-06-10', '2030-06-12', ['promo_code' => 'JUNE'])['discount']);
    assert_contains('expired', (string)pa_price($p, $rt, '2030-03-01', '2030-03-03', ['promo_code' => 'OLD'])['promo_error']);
    assert_contains('5 nights', (string)pa_price($p, $rt, '2030-03-01', '2030-03-03', ['promo_code' => 'LONG'])['promo_error']);
    assert_contains('recognise', (string)pa_price($p, $rt, '2030-03-01', '2030-03-03', ['promo_code' => 'NOPE'])['promo_error']);
}

function test_free_nights_gives_the_cheapest_nights(): void
{
    [$p, $rt] = pa_fixture();
    make_season($p, (int)$rt['id'], '2030-03-02', '2030-03-02', '6000.00');
    pa_promo($p, ['code' => 'STAY4', 'discount_type' => 'free_nights', 'stay_nights' => 4, 'pay_nights' => 3]);
    $r = pa_price($p, $rt, '2030-03-01', '2030-03-05', ['promo_code' => 'STAY4']);
    assert_eq('36000.00', $r['rooms_total']);
    assert_eq('6000.00', $r['discount']);
    assert_contains('4 nights', (string)pa_price($p, $rt, '2030-03-01', '2030-03-04', ['promo_code' => 'STAY4'])['promo_error']);
}

function test_automatic_deals_early_bird_last_minute_long_stay(): void
{
    [$p, $rt] = pa_fixture();
    pa_promo($p, ['kind' => 'early_bird', 'code' => null, 'name' => 'Early bird', 'value' => '15', 'threshold_days' => 60]);
    pa_promo($p, ['kind' => 'last_minute', 'code' => null, 'name' => 'Last minute', 'value' => '5', 'threshold_days' => 3]);
    pa_promo($p, ['kind' => 'long_stay', 'code' => null, 'name' => 'Long stay', 'value' => '10', 'threshold_days' => 7]);
    assert_eq('3000.00', pa_price($p, $rt, '2030-03-10', '2030-03-12', ['today' => '2030-01-01'])['discount']);   // early bird 15%
    assert_eq('1000.00', pa_price($p, $rt, '2030-03-10', '2030-03-12', ['today' => '2030-03-08'])['discount']);   // last minute 5%
    assert_eq('0.00', pa_price($p, $rt, '2030-03-10', '2030-03-12', ['today' => '2030-02-20'])['discount']);      // neither
    $r = pa_price($p, $rt, '2030-03-10', '2030-03-17', ['today' => '2030-02-20']);                               // long stay 10% of 70000
    assert_eq('7000.00', $r['discount']);
    assert_eq('Long stay', $r['discounts'][0]['name']);
}

function test_no_stacking_unless_the_setting_allows_it(): void
{
    [$p, $rt] = pa_fixture();
    pa_promo($p, ['kind' => 'long_stay', 'code' => null, 'name' => 'Long stay', 'value' => '10', 'threshold_days' => 7]);
    pa_promo($p, ['code' => 'FIVE', 'value' => '5']);
    pa_promo($p, ['code' => 'TWENTY', 'value' => '20']);
    $r = pa_price($p, $rt, '2030-03-10', '2030-03-17', ['promo_code' => 'FIVE']);
    assert_eq('7000.00', $r['discount']);
    assert_contains('better offer', (string)$r['promo_note']);
    assert_eq(1, count($r['discounts']));
    assert_eq('14000.00', pa_price($p, $rt, '2030-03-10', '2030-03-17', ['promo_code' => 'TWENTY'])['discount']);
    q('UPDATE properties SET allow_deal_stacking = 1 WHERE id = ?', [$p['id']]);
    $r = pa_price($p, $rt, '2030-03-10', '2030-03-17', ['promo_code' => 'FIVE']);
    assert_eq('10500.00', $r['discount']);
    assert_eq(2, count($r['discounts']));
}

function test_usage_limits_count_confirmed_bookings_and_release_on_cancel(): void
{
    [$p, $rt] = pa_fixture();
    $id = pa_promo($p, ['code' => 'ONCE', 'value' => '10', 'max_uses' => 1]);
    pa_promo($p, ['code' => 'PEREMAIL', 'value' => '10', 'max_uses_per_email' => 1]);
    [$s] = validate_search($p, ['check_in' => pa_in(30), 'check_out' => pa_in(32), 'adults' => '2']);
    $b = create_manual_booking($p, $s, [(int)$rt['id'] => 1], pa_guest(), null, ['promo_code' => 'ONCE']);
    assert_eq('2000.00', $b['discount']);
    assert_eq($id, (int)$b['promotion_id']);
    assert_eq('used', val('SELECT status FROM promotion_uses WHERE booking_id = ?', [$b['id']]));
    assert_contains('fully used', (string)pa_price($p, $rt, '2030-03-01', '2030-03-03', ['promo_code' => 'ONCE'])['promo_error']);
    assert_throws(fn() => create_manual_booking($p, $s, [(int)$rt['id'] => 1], pa_guest(), null, ['promo_code' => 'ONCE']));
    cancel_booking(reload_booking($b), 'property', 'test');
    assert_eq('released', val('SELECT status FROM promotion_uses WHERE booking_id = ?', [$b['id']]));
    assert_eq(null, pa_price($p, $rt, '2030-03-01', '2030-03-03', ['promo_code' => 'ONCE'])['promo_error']);
    create_manual_booking($p, $s, [(int)$rt['id'] => 1], pa_guest(), null, ['promo_code' => 'PEREMAIL']);
    assert_contains('already used', (string)pa_price($p, $rt, '2030-03-01', '2030-03-03', ['promo_code' => 'PEREMAIL', 'email' => 'ANA@example.com'])['promo_error']);
    assert_eq(null, pa_price($p, $rt, '2030-03-01', '2030-03-03', ['promo_code' => 'PEREMAIL', 'email' => 'other@example.com'])['promo_error']);
}

function test_room_type_restricted_code(): void
{
    [$p, $rt] = pa_fixture();
    $other = make_room_type($p, 'Other');
    pa_promo($p, ['code' => 'OTHER', 'value' => '10', 'room_type_ids' => e_json([$other])]);
    assert_contains('rooms you chose', (string)pa_price($p, $rt, '2030-03-01', '2030-03-03', ['promo_code' => 'OTHER'])['promo_error']);
}

/* ---------- Guests, ages, beds ---------- */

function test_child_ages_split_into_infants_children_and_adults(): void
{
    [$p] = pa_fixture();
    [$s, $e] = validate_search($p, ['check_in' => pa_in(10), 'check_out' => pa_in(12), 'adults' => '2', 'children' => '3', 'ages' => ['1', '8', '14']]);
    assert_eq([], $e);
    assert_eq(3, $s['adults']);
    assert_eq(1, $s['children']);
    assert_eq(1, $s['infants']);
    [, $e] = validate_search($p, ['check_in' => pa_in(10), 'check_out' => pa_in(12), 'adults' => '2', 'children' => '2', 'ages' => ['4']]);
    assert_true(isset($e['ages']));
    q('UPDATE properties SET infants_count_occupancy = 1 WHERE id = ?', [$p['id']]);
    [$s] = validate_search(row('SELECT * FROM properties WHERE id = ?', [$p['id']]), ['check_in' => pa_in(10), 'check_out' => pa_in(12), 'adults' => '2', 'children' => '1', 'ages' => ['0']]);
    assert_eq(1, $s['children']);
    assert_eq(1, $s['infants']);
}

function test_extra_guests_beds_and_season_overrides(): void
{
    [$p, $rt] = pa_fixture();
    // 3 adults + 1 child, base occupancy 2: 1 extra adult (3000) + 1 extra child (1500) per night; 1 bed 2000; infants free.
    $r = pa_price($p, $rt, '2030-03-01', '2030-03-03', [], 3, 1, 1, 1);
    $l = $r['rooms'][0];
    assert_eq('6000.00', $l['extra_adults_total']);
    assert_eq('3000.00', $l['extra_children_total']);
    assert_eq('4000.00', $l['extra_beds_total']);
    assert_eq('33000.00', $r['rooms_total']);
    $sid = make_season($p, (int)$rt['id'], '2030-03-02', '2030-03-02', '12000.00');
    q('UPDATE rate_seasons SET extra_adult_rate = 5000, extra_child_rate = NULL WHERE id = ?', [$sid]);
    $l = pa_price($p, $rt, '2030-03-01', '2030-03-03', [], 3, 1)['rooms'][0];
    assert_eq('8000.00', $l['extra_adults_total']);   // 3000 + 5000
    assert_eq('3000.00', $l['extra_children_total']); // room type rate both nights
    assert_eq('22000.00', $l['rates_total']);
}

function test_too_many_extra_beds_is_refused(): void
{
    [$p, $rt] = pa_fixture();
    [$s] = validate_search($p, ['check_in' => pa_in(20), 'check_out' => pa_in(22), 'adults' => '2']);
    assert_throws(fn() => create_hold($p, $s, [(int)$rt['id'] => 1], pa_guest(), 'website', ['beds' => [(int)$rt['id'] => 2]]));
}

/* ---------- Add-ons ---------- */

function test_each_addon_pricing_type(): void
{
    [$p, $rt] = pa_fixture();
    $a = pa_addon($p, ['name' => 'Cake', 'price' => '1000.00']);
    $b = pa_addon($p, ['name' => 'Breakfast', 'price' => '500.00', 'pricing_type' => 'per_guest_night']);
    $c = pa_addon($p, ['name' => 'Hike', 'price' => '2000.00', 'pricing_type' => 'per_guest']);
    $d = pa_addon($p, ['name' => 'Wifi', 'price' => '300.00', 'pricing_type' => 'per_night']);
    $e = pa_addon($p, ['name' => 'Pickup', 'price' => '4000.00', 'pricing_type' => 'per_item', 'max_quantity' => 3, 'info_fields' => '["Flight number"]']);
    $sel = [$a => ['qty' => 1], $b => ['qty' => 1], $c => ['qty' => 1], $d => ['qty' => 1], $e => ['qty' => 2, 'info' => ['Flight number' => 'UL 504']]];
    $r = pa_price($p, $rt, '2030-03-01', '2030-03-04', ['addons' => $sel], 2, 1);
    $by = array_column($r['addons'], 'total', 'name');
    assert_eq('1000.00', $by['Cake']);
    assert_eq('4500.00', $by['Breakfast']);   // 3 guests × 3 nights
    assert_eq('6000.00', $by['Hike']);        // 3 guests
    assert_eq('900.00', $by['Wifi']);         // 3 nights
    assert_eq('8000.00', $by['Pickup']);      // 2 vehicles
    assert_eq('20400.00', $r['addons_total']);
    $r = pa_price($p, $rt, '2030-03-01', '2030-03-04', ['addons' => [$e => ['qty' => 1]]]);
    assert_contains('flight number', (string)reset($r['addon_errors']));
    $r = pa_price($p, $rt, '2030-03-01', '2030-03-04', ['addons' => [$e => ['qty' => 5, 'info' => ['Flight number' => 'X']]]]);
    assert_contains('at most 3', (string)reset($r['addon_errors']));
}

function test_addon_lead_time_and_availability(): void
{
    [$p, $rt] = pa_fixture();
    $a = pa_addon($p, ['name' => 'Pickup', 'lead_hours' => 72]);
    $soon = add_days(property_today($p), 1);
    $r = pa_price($p, $rt, $soon, add_days($soon, 2), ['addons' => [$a => ['qty' => 1]]]);
    assert_contains('72 hours', (string)reset($r['addon_errors']));
    $r = pa_price($p, $rt, $soon, add_days($soon, 2), ['addons' => [$a => ['qty' => 1]], 'enforce_lead' => false]);  // owner/manual bookings
    assert_eq([], $r['addon_errors']);
    $later = pa_addon($p, ['name' => 'Xmas dinner', 'available_from' => '2030-12-20', 'available_to' => '2030-12-26']);
    assert_contains('dates', (string)reset(pa_price($p, $rt, '2030-03-01', '2030-03-03', ['addons' => [$later => ['qty' => 1]]])['addon_errors']));
}

function test_full_pricing_order_with_taxable_and_untaxed_addons(): void
{
    [$p, $rt] = pa_fixture(['service_charge_percent' => '10.00', 'vat_percent' => '18.00', 'deposit_type' => 'percent', 'deposit_percent' => '50.00']);
    pa_promo($p, ['code' => 'TEN', 'value' => '10']);
    $tax = pa_addon($p, ['name' => 'Dinner', 'price' => '1000.00', 'taxable' => 1]);
    $free = pa_addon($p, ['name' => 'Donation', 'price' => '500.00', 'taxable' => 0]);
    // Rooms 20000 + 1 extra adult × 2 nights 6000 = 26000 → −10% = 23400 → add-ons 1500 (1000 taxable)
    // service 10% of 24400 = 2440 → VAT 18% of 26840 = 4831.20 → total 23400 + 1500 + 2440 + 4831.20 = 32171.20, deposit 50%.
    $r = pa_price($p, $rt, '2030-03-01', '2030-03-03', ['promo_code' => 'TEN', 'addons' => [$tax => ['qty' => 1], $free => ['qty' => 1]]], 3);
    assert_eq('26000.00', $r['rooms_total']);
    assert_eq('2600.00', $r['discount']);
    assert_eq('1500.00', $r['addons_total']);
    assert_eq('24900.00', $r['subtotal']);
    assert_eq('2440.00', $r['service_charge']);
    assert_eq('4831.20', $r['vat']);
    assert_eq('32171.20', $r['total']);
    assert_eq('16085.60', $r['deposit_due']);
}

function test_hold_saves_addons_snapshot_and_owner_can_add_and_remove(): void
{
    [$p, $rt] = pa_fixture(['vat_percent' => '10.00']);
    $a = pa_addon($p, ['name' => 'Cake', 'price' => '1000.00']);
    [$s] = validate_search($p, ['check_in' => pa_in(15), 'check_out' => pa_in(17), 'adults' => '2']);
    $b = create_hold($p, $s, [(int)$rt['id'] => 1], pa_guest(), 'website', ['addons' => [$a => ['qty' => 1]]]);
    assert_eq('1000.00', $b['addons_total']);
    assert_eq('23100.00', $b['total']);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM booking_addons WHERE booking_id = ?', [$b['id']]));
    q('UPDATE addons SET price = 9999 WHERE id = ?', [$a]);   // later price changes never touch the booking
    assert_eq('1000.00', val('SELECT total FROM booking_addons WHERE booking_id = ?', [$b['id']]));
    $owner = owner_of($p);
    act_as($owner, $p);
    $b2 = make_booking_confirmed_from($b);
    $res = http('POST', '/dashboard/bookings/' . $b2['id'], ['do' => 'addon_add', 'addon_id' => (string)$a, 'qty' => '1']);
    assert_status(302, $res);
    $b2 = reload_booking($b2);
    assert_eq('10999.00', $b2['addons_total']);
    assert_eq('34098.90', $b2['total']);   // + 9999 + 10% VAT
    $line = (int)val('SELECT MAX(id) FROM booking_addons WHERE booking_id = ?', [$b2['id']]);
    http('POST', '/dashboard/bookings/' . $b2['id'], ['do' => 'addon_remove', 'line_id' => (string)$line]);
    assert_eq('23100.00', reload_booking($b2)['total']);
    assert_eq(1, (int)val("SELECT COUNT(*) FROM activity_logs WHERE action = 'booking.addon_removed'"));
}

function make_booking_confirmed_from(array $b): array
{
    confirm_booking($b, ['method' => 'manual']);
    return reload_booking($b);
}

/* ---------- Dashboard pages and tenancy ---------- */

function test_dashboard_promotion_and_addon_pages(): void
{
    [$p] = pa_fixture();
    act_as(owner_of($p), $p);
    foreach (['/dashboard/promotions', '/dashboard/promotions/new', '/dashboard/addons', '/dashboard/addons/new', '/dashboard/addons/schedule'] as $u) assert_status(200, http('GET', $u), $u);
    $res = http('POST', '/dashboard/promotions/new', ['kind' => 'code', 'code' => 'summer 10', 'name' => 'Summer', 'discount_type' => 'percent', 'value' => '10', 'is_active' => '1']);
    assert_status(302, $res);
    assert_eq('SUMMER10', val('SELECT code FROM promotions WHERE property_id = ?', [$p['id']]));
    $res = http('POST', '/dashboard/addons/new', ['name' => 'Kayak', 'price' => '2500', 'pricing_type' => 'per_item', 'max_quantity' => '2', 'info_fields_text' => 'Preferred time, Size', 'lead_hours' => '0', 'taxable' => '1', 'is_active' => '1']);
    assert_status(302, $res);
    assert_eq(['Preferred time', 'Size'], json_decode((string)val('SELECT info_fields FROM addons WHERE property_id = ? AND name = ?', [$p['id'], 'Kayak']), true));
    assert_contains('Kayak', http('GET', '/dashboard/addons')['body']);
}

function test_tenant_isolation_for_promotions_and_addons(): void
{
    [$a, $rtA] = pa_fixture();
    $promo = pa_promo($a, ['code' => 'SECRET', 'value' => '50']);
    $addon = pa_addon($a, ['name' => 'Private chef']);
    $b = make_property(['slug' => 'other-pa', 'code' => 'OTP']);
    act_as(owner_of($b), $b);
    assert_status(404, http('GET', '/dashboard/promotions/' . $promo));
    assert_status(404, http('GET', '/dashboard/addons/' . $addon));
    assert_status(404, http('POST', '/dashboard/promotions/' . $promo, ['do' => 'delete']));
    assert_not_contains('SECRET', http('GET', '/dashboard/promotions')['body']);
    assert_not_contains('Private chef', http('GET', '/dashboard/addons')['body']);
    // B's guests can't use A's code or add-on.
    $rtB = row('SELECT * FROM room_types WHERE id = ?', [make_room_type($b, 'B room')]);
    assert_contains('recognise', (string)pa_price($b, $rtB, '2030-03-01', '2030-03-03', ['promo_code' => 'SECRET'])['promo_error']);
    assert_true((bool)pa_price($b, $rtB, '2030-03-01', '2030-03-03', ['addons' => [$addon => ['qty' => 1]]])['addon_errors']);
    // B's owner can't remove an add-on line from A's booking.
    [$s] = validate_search($a, ['check_in' => pa_in(25), 'check_out' => pa_in(27), 'adults' => '2']);
    $bk = create_manual_booking($a, $s, [(int)$rtA['id'] => 1], pa_guest());
    $bk = booking_addon_add($bk, addons_price($a, $bk['check_in'], $bk['check_out'], 2, [(int)$rtA['id']], [$addon => ['qty' => 1]], false)['lines'][0]);
    assert_status(404, http('POST', '/dashboard/bookings/' . $bk['id'], ['do' => 'addon_remove', 'line_id' => (string)val('SELECT id FROM booking_addons WHERE booking_id = ?', [$bk['id']])]));
    assert_eq(1, (int)val('SELECT COUNT(*) FROM booking_addons WHERE booking_id = ?', [$bk['id']]));
}
