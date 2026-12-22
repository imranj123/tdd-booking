<?php
declare(strict_types=1);

// Phase 8: guest growth extras.

function p8_fixture(string $slug, string $code): array
{
    $p = make_property(['slug' => $slug, 'name' => 'P8 ' . $slug, 'code' => $code]);
    $rt = make_room_type($p, 'Garden Room');
    $u = make_unit($p, $rt, 'Garden 1');
    return [$p, $rt, $u];
}

/** make_booking plus the guest link token the public pages need. */
function p8_booking(array $p, int $rt, int $u, string $in, string $out, string $status = 'confirmed'): int
{
    $id = make_booking($p, $rt, $u, $in, $out, $status);
    q('UPDATE bookings SET manage_token = ? WHERE id = ?', [random_token(24), $id]);
    return $id;
}

/** The flash message on a page, to explain a failed step. */
function p8_flash(string $body): string
{
    preg_match_all('#class="(?:flash|field-error|error)[^"]*"[^>]*>(.*?)</#s', $body, $m);
    return trim(strip_tags(implode(' | ', $m[1] ?? [])));
}

function p8_days(int $n): string { return date('Y-m-d', strtotime("+$n days")); }

/* ---------- review requests ---------- */

function test_review_link_only_when_feature_on_and_link_saved(): void
{
    [$p, $rt, $u] = p8_fixture('p8-rev', 'PRV');
    $bid = p8_booking($p, $rt, $u, p8_days(-4), p8_days(-1), 'checked_out');
    $b = row('SELECT * FROM bookings WHERE id = ?', [$bid]);
    $p = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    assert_true(!review_can_ask($p, $b), 'feature off');
    save_feature('review_requests', 'on', []);
    assert_true(!review_can_ask($p, $b), 'no link saved');
    q('UPDATE properties SET review_url = ? WHERE id = ?', ['https://g.page/r/abc/review', $p['id']]);
    $p = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    assert_true(review_can_ask($p, $b));
    assert_contains('Leave a review', http('GET', '/p8-rev/manage/' . $b['manage_token'])['body']);

    $res = http('GET', '/p8-rev/thanks/' . $b['manage_token']);
    assert_status(302, $res);
    assert_eq('https://g.page/r/abc/review', $res['headers']['Location'] ?? '');
    $first = val('SELECT review_clicked_at FROM bookings WHERE id = ?', [$bid]);
    assert_true($first !== null, 'click recorded');
    http('GET', '/p8-rev/thanks/' . $b['manage_token']);
    assert_eq($first, val('SELECT review_clicked_at FROM bookings WHERE id = ?', [$bid]), 'first click kept');
    assert_status(404, http('GET', '/p8-rev/thanks/' . str_repeat('ab', 24)));
}

function test_review_not_offered_before_the_stay_or_for_ota_and_test_bookings(): void
{
    [$p, $rt, $u] = p8_fixture('p8-rev2', 'PRW');
    save_feature('review_requests', 'on', []);
    q('UPDATE properties SET review_url = ? WHERE id = ?', ['https://g.page/r/abc/review', $p['id']]);
    $p = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    $future = row('SELECT * FROM bookings WHERE id = ?', [p8_booking($p, $rt, $u, p8_days(3), p8_days(5))]);
    assert_true(!review_can_ask($p, $future), 'stay not over');
    assert_status(404, http('GET', '/p8-rev2/thanks/' . $future['manage_token']));
    $ota = p8_booking($p, $rt, $u, p8_days(-6), p8_days(-5), 'checked_out');
    q("UPDATE bookings SET source = 'ota' WHERE id = ?", [$ota]);
    assert_true(!review_can_ask($p, row('SELECT * FROM bookings WHERE id = ?', [$ota])), 'OTA');
    $test = p8_booking($p, $rt, $u, p8_days(-8), p8_days(-7), 'checked_out');
    q('UPDATE bookings SET is_test = 1 WHERE id = ?', [$test]);
    assert_true(!review_can_ask($p, row('SELECT * FROM bookings WHERE id = ?', [$test])), 'test booking');
}

function test_after_stay_email_carries_the_review_button(): void
{
    [$p, $rt, $u] = p8_fixture('p8-rev3', 'PRX');
    save_feature('guest_messages', 'on', []);
    save_feature('review_requests', 'on', []);
    q('UPDATE properties SET review_url = ? WHERE id = ?', ['https://g.page/r/xyz/review', $p['id']]);
    q('INSERT INTO guest_message_settings (property_id, kind, is_enabled, days, updated_at) VALUES (?, ?, 1, 1, ?)', [$p['id'], 'post_stay', now()]);
    $bid = p8_booking($p, $rt, $u, p8_days(-5), p8_days(-2), 'checked_out');
    send_guest_messages();
    $html = (string)val("SELECT html FROM email_log WHERE template = 'guest_post_stay' AND booking_id = ?", [$bid]);
    assert_contains('Leave a review', $html);
    assert_contains('/p8-rev3/thanks/', $html);
}

function test_review_settings_validate_link_and_stay_per_property(): void
{
    [$a] = p8_fixture('p8-reva', 'PRA');
    [$b] = p8_fixture('p8-revb', 'PRB');
    act_as(owner_of($a), $a);
    assert_status(404, http('GET', '/dashboard/settings/growth'), 'hidden while off');
    save_feature('review_requests', 'selected', [(int)$a['id']]);
    assert_status(200, http('GET', '/dashboard/settings/growth'));
    $bad = http('POST', '/dashboard/settings/growth', ['review_url' => 'javascript:alert(1)']);
    assert_contains('starting with https://', $bad['body']);
    http('POST', '/dashboard/settings/growth', ['review_url' => 'https://g.page/r/aaa/review']);
    assert_eq('https://g.page/r/aaa/review', val('SELECT review_url FROM properties WHERE id = ?', [$a['id']]));
    assert_eq(null, val('SELECT review_url FROM properties WHERE id = ?', [$b['id']]), 'other property untouched');
    act_as(owner_of($b), $b);
    assert_status(404, http('GET', '/dashboard/settings/growth'), 'not switched on for B');
}

/* ---------- "Best price here" badge ---------- */

function test_direct_badge_and_perks_show_only_when_on_and_per_property(): void
{
    [$a] = p8_fixture('p8-dpa', 'PDA');
    [$b] = p8_fixture('p8-dpb', 'PDB');
    q('UPDATE properties SET direct_badge = ?, direct_perks = ? WHERE id IN (?, ?)', ['Lowest price here', "Free breakfast\nLate check-out", $a['id'], $b['id']]);
    assert_true(!str_contains(http('GET', '/p8-dpa')['body'], 'Free breakfast'), 'feature off');
    save_feature('direct_perks', 'selected', [(int)$a['id']]);
    $body = http('GET', '/p8-dpa')['body'];
    assert_contains('Lowest price here', $body);
    assert_contains('Free breakfast', $body);
    assert_true(!str_contains(http('GET', '/p8-dpb')['body'], 'Free breakfast'), 'B not switched on');
}

function test_direct_perks_settings_limit_lines_and_escape(): void
{
    [$a] = p8_fixture('p8-dpc', 'PDC');
    save_feature('direct_perks', 'on', []);
    act_as(owner_of($a), $a);
    $bad = http('POST', '/dashboard/settings/growth', ['direct_badge' => '', 'direct_perks' => "a\nb\nc\nd\ne"]);
    assert_contains('Up to four lines', $bad['body']);
    http('POST', '/dashboard/settings/growth', ['direct_badge' => 'Best <b>rate</b>', 'direct_perks' => "Free <i>tea</i>"]);
    $body = http('GET', '/p8-dpc')['body'];
    assert_contains('Best &lt;b&gt;rate&lt;/b&gt;', $body);
    assert_contains('Free &lt;i&gt;tea&lt;/i&gt;', $body);
}

/* ---------- returning-guest offers ---------- */

function test_returning_guest_offer_needs_an_ended_stay_here(): void
{
    [$a, $rt, $u] = p8_fixture('p8-rga', 'RGA');
    [$b, $rtB, $uB] = p8_fixture('p8-rgb', 'RGB');
    insert('promotions', ['property_id' => $a['id'], 'kind' => 'returning', 'name' => 'Welcome back', 'discount_type' => 'percent', 'value' => '10', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $rtRow = row('SELECT * FROM room_types WHERE id = ?', [$rt]);
    $a = row('SELECT * FROM properties WHERE id = ?', [$a['id']]);
    $price = fn(string $email) => price_booking($a, p8_days(30), p8_days(32), [['room_type' => $rtRow, 'adults' => 2, 'children' => 0]], ['email' => $email])['discount'];

    // An ended stay at B (other property), a future stay at A and an OTA stay at A do not count.
    $old = make_booking($b, $rtB, $uB, p8_days(-10), p8_days(-8), 'checked_out');
    q('UPDATE bookings SET guest_email = ? WHERE id = ?', ['ana@example.com', $old]);
    $fut = make_booking($a, $rt, $u, p8_days(5), p8_days(6));
    q('UPDATE bookings SET guest_email = ? WHERE id = ?', ['ana@example.com', $fut]);
    save_feature('returning_guests', 'on', []);
    assert_eq('0.00', (string)$price('ana@example.com'), 'no ended stay here');
    $ota = make_booking($a, $rt, $u, p8_days(-20), p8_days(-18), 'checked_out');
    q("UPDATE bookings SET guest_email = ?, source = 'ota' WHERE id = ?", ['ana@example.com', $ota]);
    assert_eq('0.00', (string)$price('ana@example.com'), 'OTA stay');

    $real = make_booking($a, $rt, $u, p8_days(-6), p8_days(-4), 'checked_out');
    q('UPDATE bookings SET guest_email = ? WHERE id = ?', ['ana@example.com', $real]);
    assert_true((float)$price('ANA@example.com') > 0, 'returning guest gets the offer');
    assert_eq('0.00', (string)$price('someone@example.com'), 'new guest');

    save_feature('returning_guests', 'off', []);
    assert_eq('0.00', (string)$price('ana@example.com'), 'feature off');
}

function test_returning_kind_offered_only_while_feature_on(): void
{
    [$a] = p8_fixture('p8-rgc', 'RGC');
    act_as(owner_of($a), $a);
    assert_true(!str_contains(http('GET', '/dashboard/promotions/new')['body'], 'Returning guest'), 'hidden while off');
    save_feature('returning_guests', 'selected', [(int)$a['id']]);
    assert_contains('Returning guest', http('GET', '/dashboard/promotions/new')['body']);
}

/* ---------- price suggestions ---------- */

function test_price_suggestions_raise_when_full_lower_when_empty_and_never_change_rates(): void
{
    [$p, $rt, $u] = p8_fixture('p8-ps', 'PPS');
    $p = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    $today = property_today($p);
    $base = val('SELECT base_rate FROM room_types WHERE id = ?', [$rt]);
    // One unit: book all of week 1, nothing in week 2.
    make_booking($p, $rt, $u, $today, add_days($today, 7));
    $rows = price_suggestions($p, $today);
    assert_eq('raise', $rows[0]['action'], 'full week');
    assert_eq('lower', $rows[1]['action'], 'empty week soon');
    assert_eq(null, $rows[5]['action'], 'empty week far away');
    assert_eq($base, val('SELECT base_rate FROM room_types WHERE id = ?', [$rt]), 'rates unchanged');
    assert_eq(0, (int)val('SELECT COUNT(*) FROM rate_seasons WHERE property_id = ?', [$p['id']]), 'no seasons made');
}

function test_price_suggestions_page_is_per_property_and_behind_flag(): void
{
    [$a, $rtA] = p8_fixture('p8-psa', 'PSA');
    [$b] = p8_fixture('p8-psb', 'PSB');
    q("UPDATE room_types SET name = 'Secret B Suite' WHERE property_id = ?", [$b['id']]);
    act_as(owner_of($a), $a);
    assert_status(404, http('GET', '/dashboard/rates/suggestions'));
    save_feature('price_suggestions', 'on', []);
    $body = http('GET', '/dashboard/rates/suggestions')['body'];
    assert_contains('Garden Room', $body);
    assert_true(!str_contains($body, 'Secret B Suite'), 'no other property');
}

/* ---------- experiences and transfers ---------- */

function test_experiences_group_on_extras_and_supplier_stays_private(): void
{
    [$p, $rt] = p8_fixture('p8-ex', 'PEX');
    insert('addons', ['property_id' => $p['id'], 'name' => 'Airport pickup', 'price' => '9000.00', 'pricing_type' => 'per_booking', 'max_quantity' => 1, 'lead_hours' => 0, 'taxable' => 0, 'is_active' => 1,
        'category' => 'transfer', 'supplier_name' => 'Driver Nimal', 'supplier_phone' => '+94 77 123 4567', 'supplier_email' => 'nimal@example.com', 'created_at' => now(), 'updated_at' => now()]);
    insert('addons', ['property_id' => $p['id'], 'name' => 'Tea factory tour', 'price' => '5000.00', 'pricing_type' => 'per_booking', 'max_quantity' => 1, 'lead_hours' => 0, 'taxable' => 0, 'is_active' => 1,
        'category' => 'experience', 'created_at' => now(), 'updated_at' => now()]);
    $q = '/p8-ex/extras?check_in=' . p8_days(20) . '&check_out=' . p8_days(22) . '&adults=2&children=0&qty[' . $rt . ']=1';
    $off = http('GET', $q)['body'];
    assert_contains('Airport pickup', $off);
    assert_true(!str_contains($off, '>Transfers<'), 'no groups while off');
    save_feature('experiences', 'on', []);
    $on = http('GET', $q)['body'];
    assert_contains('>Transfers<', $on);
    assert_contains('>Experiences<', $on);
    assert_true(strpos($on, 'Tea factory tour') < strpos($on, 'Airport pickup'), 'experiences before transfers');
    assert_true(!str_contains($on, 'Nimal'), 'supplier never shown to guests');
}

function test_supplier_on_schedule_with_email_and_no_guest_contact(): void
{
    [$p, $rt, $u] = p8_fixture('p8-ex2', 'PEY');
    [$other] = p8_fixture('p8-ex3', 'PEZ');
    save_feature('experiences', 'on', []);
    $aid = insert('addons', ['property_id' => $p['id'], 'name' => 'Airport pickup', 'price' => '9000.00', 'pricing_type' => 'per_booking', 'max_quantity' => 1, 'lead_hours' => 0, 'taxable' => 0, 'is_active' => 1,
        'category' => 'transfer', 'supplier_name' => 'Driver Nimal', 'supplier_email' => 'nimal@example.com', 'created_at' => now(), 'updated_at' => now()]);
    $bid = p8_booking($p, $rt, $u, p8_days(2), p8_days(4));
    insert('booking_addons', ['property_id' => $p['id'], 'booking_id' => $bid, 'addon_id' => $aid, 'name' => 'Airport pickup', 'pricing_type' => 'per_booking', 'unit_price' => '9000.00',
        'quantity' => 1, 'total' => '9000.00', 'taxable' => 0, 'info' => e_json(['Flight number' => 'UL 504']), 'service_date' => p8_days(2), 'created_at' => now()]);
    act_as(owner_of($p), $p);
    $body = http('GET', '/dashboard/addons/schedule')['body'];
    assert_contains('Driver Nimal', $body);
    assert_contains('mailto:nimal%40example.com', $body);
    assert_contains('UL%20504', $body);
    $email = (string)val('SELECT guest_email FROM bookings WHERE id = ?', [$bid]);
    assert_true(!str_contains($body, rawurlencode($email)), 'guest email not sent to supplier');
    act_as(owner_of($other), $other);
    assert_true(!str_contains(http('GET', '/dashboard/addons/schedule')['body'], 'Driver Nimal'), 'other property');
}

function test_addon_form_saves_category_and_supplier_only_when_on(): void
{
    [$p] = p8_fixture('p8-ex4', 'PEW');
    act_as(owner_of($p), $p);
    assert_true(!str_contains(http('GET', '/dashboard/addons/new')['body'], 'supplier_name'), 'hidden while off');
    save_feature('experiences', 'selected', [(int)$p['id']]);
    $r = http('POST', '/dashboard/addons/new', ['name' => 'Safari', 'price' => '15000', 'pricing_type' => 'per_booking', 'max_quantity' => '1', 'lead_hours' => '0', 'min_nights' => '0',
        'category' => 'experience', 'supplier_name' => 'Yala Jeeps', 'supplier_email' => 'jeeps@example.com', 'is_active' => '1']);
    assert_eq(302, $r['status'], 'add-on saved: ' . p8_flash($r['body']));
    $a = row("SELECT * FROM addons WHERE property_id = ? AND name = 'Safari'", [$p['id']]);
    assert_eq('experience', $a['category'] ?? null);
    assert_eq('Yala Jeeps', $a['supplier_name'] ?? null);
}

/* ---------- bank transfer slips ---------- */

function p8_slip_file(string $bytes): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'slip');
    file_put_contents($tmp, $bytes);
    return ['name' => 'slip.jpg', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
}

function p8_png(): string { return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='); }

function p8_bank_booking(array $p, int $rt, int $u): array
{
    $bid = p8_booking($p, $rt, $u, p8_days(10), p8_days(12));
    q("UPDATE bookings SET payment_method = 'bank_transfer', total = '20000.00', amount_paid = '0.00', currency = 'LKR' WHERE id = ?", [$bid]);
    return row('SELECT * FROM bookings WHERE id = ?', [$bid]);
}

function test_slip_upload_checks_feature_method_and_real_file_type(): void
{
    [$p, $rt, $u] = p8_fixture('p8-sl', 'PSL');
    $p = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    $b = p8_bank_booking($p, $rt, $u);
    [$id, $err] = store_payment_slip($p, $b, p8_slip_file(p8_png()), '20000', null);
    assert_eq(null, $id, 'feature off');
    save_feature('payment_slips', 'on', []);
    assert_contains('Send us your slip', http('GET', '/p8-sl/manage/' . $b['manage_token'])['body']);
    [$id, $err] = store_payment_slip($p, $b, p8_slip_file('<?php echo "hi";'), null, null);
    assert_eq(null, $id, 'not an image');
    assert_contains('JPG', (string)$err);
    [$id] = store_payment_slip($p, $b, p8_slip_file("%PDF-1.4\n%fake"), '20000', 'Sent from BOC');
    assert_true($id > 0, 'pdf accepted');
    $s = row('SELECT * FROM payment_slips WHERE id = ?', [$id]);
    assert_eq('application/pdf', $s['mime']);
    assert_true(str_starts_with($s['path'], 'slips/p' . $p['id'] . '/'), 'private folder');
    assert_eq('0.00', (string)val('SELECT amount_paid FROM bookings WHERE id = ?', [$b['id']]), 'a slip alone counts nothing');
    $card = p8_booking($p, $rt, $u, p8_days(20), p8_days(21));
    q("UPDATE bookings SET payment_method = 'payhere', total = '1000.00' WHERE id = ?", [$card]);
    [$id2] = store_payment_slip($p, row('SELECT * FROM bookings WHERE id = ?', [$card]), p8_slip_file(p8_png()), null, null);
    assert_eq(null, $id2, 'not a bank transfer booking');
}

function test_staff_accept_records_payment_once_and_other_property_cannot_see(): void
{
    [$p, $rt, $u] = p8_fixture('p8-sl2', 'PSM');
    [$other] = p8_fixture('p8-sl3', 'PSN');
    save_feature('payment_slips', 'on', []);
    $p = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    $b = p8_bank_booking($p, $rt, $u);
    [$sid] = store_payment_slip($p, $b, p8_slip_file(p8_png()), '20000', null);
    act_as(owner_of($p), $p);
    $url = '/dashboard/bookings/' . $b['id'];
    assert_contains('Bank transfer slips', http('GET', $url)['body']);
    $view = http('GET', $url . '/slips/' . $sid);
    assert_status(200, $view);
    assert_eq('image/png', $view['headers']['Content-Type'] ?? '');
    $r = http('POST', $url, ['do' => 'slip_accept', 'slip' => (string)$sid, 'amount' => '15000']);
    assert_eq(302, $r['status'], 'accept redirects: ' . p8_flash($r['body']));
    $after = http('GET', $url)['body'];
    assert_contains('Payment recorded from the slip', $after, p8_flash($after));
    http('POST', $url, ['do' => 'slip_accept', 'slip' => (string)$sid, 'amount' => '15000']);
    assert_eq('15000.00', (string)val('SELECT amount_paid FROM bookings WHERE id = ?', [$b['id']]), 'recorded once, staff amount');
    assert_eq('accepted', val('SELECT status FROM payment_slips WHERE id = ?', [$sid]));
    act_as(owner_of($other), $other);
    assert_status(404, http('GET', $url . '/slips/' . $sid));
    http('POST', '/dashboard/bookings/' . $b['id'], ['do' => 'slip_reject', 'slip' => $sid]);
    assert_eq('accepted', val('SELECT status FROM payment_slips WHERE id = ?', [$sid]), 'other property cannot decide');
}

/* ---------- gift vouchers ---------- */

function test_voucher_sell_use_partly_and_never_overpay(): void
{
    [$p, $rt, $u] = p8_fixture('p8-gv', 'PGV');
    save_feature('gift_vouchers', 'on', []);
    $p = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    [$vid, $e] = create_gift_voucher($p, ['amount' => '0', 'paid_by' => 'cash'], null);
    assert_eq(null, $vid);
    [$vid] = create_gift_voucher($p, ['amount' => '30000', 'paid_by' => 'bank_transfer', 'recipient_email' => 'friend@example.com', 'expires_on' => p8_days(100)], null);
    $v = row('SELECT * FROM gift_vouchers WHERE id = ?', [$vid]);
    assert_true((bool)preg_match('/^GV-[A-Z0-9]{5}-[A-Z0-9]{5}$/', $v['code']), 'code shape');

    $bid = p8_booking($p, $rt, $u, p8_days(10), p8_days(12));
    q("UPDATE bookings SET total = '20000.00', amount_paid = '5000.00', currency = ? WHERE id = ?", [$p['currency'], $bid]);
    $b = row('SELECT * FROM bookings WHERE id = ?', [$bid]);
    [$used, $err] = redeem_gift_voucher($p, $b, strtolower($v['code']), null, null);
    assert_eq(null, $err);
    assert_eq('15000.00', (string)$used, 'only what is left to pay');
    assert_eq('20000.00', (string)val('SELECT amount_paid FROM bookings WHERE id = ?', [$bid]));
    assert_eq('15000.00', (string)val('SELECT balance FROM gift_vouchers WHERE id = ?', [$vid]));
    [, $err] = redeem_gift_voucher($p, row('SELECT * FROM bookings WHERE id = ?', [$bid]), $v['code'], null, null);
    assert_contains('Nothing is left', (string)$err);
    assert_eq('15000.00', (string)val('SELECT balance FROM gift_vouchers WHERE id = ?', [$vid]), 'balance unchanged');

    q('UPDATE gift_vouchers SET expires_on = ? WHERE id = ?', [p8_days(-1), $vid]);
    $b2 = p8_booking($p, $rt, $u, p8_days(30), p8_days(31));
    q("UPDATE bookings SET total = '5000.00', currency = ? WHERE id = ?", [$p['currency'], $b2]);
    [, $err] = redeem_gift_voucher($p, row('SELECT * FROM bookings WHERE id = ?', [$b2]), $v['code'], null, null);
    assert_contains('expired', (string)$err);
}

function test_voucher_codes_stay_inside_their_property(): void
{
    [$a, $rtA, $uA] = p8_fixture('p8-gva', 'PGA');
    [$b, $rtB, $uB] = p8_fixture('p8-gvb', 'PGB');
    save_feature('gift_vouchers', 'on', []);
    $a = row('SELECT * FROM properties WHERE id = ?', [$a['id']]);
    $b = row('SELECT * FROM properties WHERE id = ?', [$b['id']]);
    [$vid] = create_gift_voucher($a, ['amount' => '10000', 'paid_by' => 'cash'], null);
    $code = val('SELECT code FROM gift_vouchers WHERE id = ?', [$vid]);
    $bk = p8_booking($b, $rtB, $uB, p8_days(10), p8_days(11));
    q("UPDATE bookings SET total = '5000.00', currency = ? WHERE id = ?", [$b['currency'], $bk]);
    [, $err] = redeem_gift_voucher($b, row('SELECT * FROM bookings WHERE id = ?', [$bk]), $code, null, null);
    assert_contains('No voucher', (string)$err);
    act_as(owner_of($b), $b);
    assert_status(404, http('GET', '/dashboard/vouchers/' . $vid));
    assert_true(!str_contains(http('GET', '/dashboard/vouchers')['body'], (string)$code), 'not in B list');
    act_as(owner_of($a), $a);
    $page = http('POST', '/dashboard/vouchers/new', ['amount' => '2500', 'paid_by' => 'cash', 'recipient_email' => 'gift@example.com', 'send' => '1']);
    assert_status(302, $page);
    assert_eq(1, (int)val("SELECT COUNT(*) FROM email_log WHERE property_id = ? AND template = 'gift_voucher' AND to_email = 'gift@example.com'", [$a['id']]));
    $form = http('GET', '/dashboard/bookings/' . p8_booking($a, $rtA, $uA, p8_days(40), p8_days(41)))['body'];
    assert_true(!str_contains($form, '<option value="gift_voucher"'), 'not a hand-typed method');
}

/* ---------- Google hotel list feed ---------- */

function test_google_feed_lists_only_ready_opted_in_properties(): void
{
    [$a] = p8_fixture('p8-ga', 'PGC');
    [$b] = p8_fixture('p8-gb', 'PGD');
    $ready = ['address' => '12 Lake Road', 'city' => 'Kandy', 'country' => 'Sri Lanka', 'latitude' => '7.2906', 'longitude' => '80.6337', 'phone' => '+94 81 222 3333', 'type' => 'villa', 'google_listing' => 1];
    foreach ([$a, $b] as $x) update_where('properties', $ready, 'id = ?', [$x['id']]);
    q("UPDATE properties SET name = 'Lake & Hill' WHERE id = ?", [$a['id']]);
    q('UPDATE properties SET phone = NULL WHERE id = ?', [$b['id']]);
    assert_true(!str_contains(http('GET', '/google/hotels.xml')['body'], 'isthoppu-' . $a['id'] . '<'), 'feature off');
    save_feature('google_links', 'on', []);
    $xml = http('GET', '/google/hotels.xml');
    assert_status(200, $xml);
    assert_contains('<id>isthoppu-' . $a['id'] . '</id>', $xml['body']);
    assert_contains('Lake &amp; Hill', $xml['body']);
    assert_contains('<country>LK</country>', $xml['body']);
    assert_true(!str_contains($xml['body'], 'isthoppu-' . $b['id'] . '<'), 'missing phone');
    assert_true(simplexml_load_string($xml['body']) !== false || !function_exists('simplexml_load_string'), 'valid XML');
    q('UPDATE properties SET google_listing = 0 WHERE id = ?', [$a['id']]);
    assert_true(!str_contains(http('GET', '/google/hotels.xml')['body'], 'isthoppu-' . $a['id'] . '<'), 'opted out');
}

function test_google_settings_show_gaps_and_save_opt_in_per_property(): void
{
    [$a] = p8_fixture('p8-gc', 'PGE');
    [$b] = p8_fixture('p8-gd', 'PGF');
    save_feature('google_links', 'on', []);
    act_as(owner_of($a), $a);
    $page = http('GET', '/dashboard/settings/growth')['body'];
    assert_contains('not approved yet', $page);
    assert_contains('Add latitude and longitude', $page);
    http('POST', '/dashboard/settings/growth', ['google_listing' => '1']);
    assert_eq(1, (int)val('SELECT google_listing FROM properties WHERE id = ?', [$a['id']]));
    assert_eq(0, (int)val('SELECT google_listing FROM properties WHERE id = ?', [$b['id']]));
    http('POST', '/dashboard/settings/growth', []);
    assert_eq(0, (int)val('SELECT google_listing FROM properties WHERE id = ?', [$a['id']]), 'unticking saves 0');
}

/* ---------- owner phone app ---------- */

function test_app_manifest_worker_and_today_page(): void
{
    [$a, $rt, $u] = p8_fixture('p8-app', 'PAP');
    [$b, $rtB, $uB] = p8_fixture('p8-apb', 'PAQ');
    $a = row('SELECT * FROM properties WHERE id = ?', [$a['id']]);
    $today = property_today($a);
    $arr = p8_booking($a, $rt, $u, $today, add_days($today, 2));
    q("UPDATE bookings SET guest_name = 'Arriving Ana' WHERE id = ?", [$arr]);
    $other = p8_booking($b, $rtB, $uB, $today, add_days($today, 1));
    q("UPDATE bookings SET guest_name = 'Other Olga' WHERE id = ?", [$other]);
    act_as(owner_of($a), $a);
    assert_status(404, http('GET', '/dashboard/today'), 'off');
    assert_true(!str_contains(http('GET', '/dashboard')['body'], 'app.webmanifest'), 'no manifest while off');
    save_feature('owner_app', 'selected', [(int)$a['id']]);
    $page = http('GET', '/dashboard/today')['body'];
    assert_contains('Arriving Ana', $page);
    assert_true(!str_contains($page, 'Other Olga'), 'other property');
    assert_contains('rel="manifest"', $page);
    $m = json_decode(http('GET', '/app.webmanifest')['body'], true);
    assert_eq('/dashboard/today', $m['start_url'] ?? null);
    $sw = http('GET', '/sw.js');
    assert_status(200, $sw);
    assert_contains("r.mode === 'navigate'", $sw['body']);
    assert_true(!str_contains($sw['body'], '/dashboard/bookings'), 'worker never caches booking pages');
}

/* ---------- Sinhala and Tamil ---------- */

function test_sinhala_and_tamil_only_where_switched_on(): void
{
    [$a] = p8_fixture('p8-la', 'PLA');
    [$b] = p8_fixture('p8-lb', 'PLB');
    q("UPDATE properties SET languages = 'en,si,ta' WHERE id IN (?, ?)", [$a['id'], $b['id']]);
    $a = row('SELECT * FROM properties WHERE id = ?', [$a['id']]);
    $b = row('SELECT * FROM properties WHERE id = ?', [$b['id']]);
    assert_eq(['en'], property_languages($a), 'off');
    assert_eq('en', resolve_lang($a, ['lang' => 'si']));
    save_feature('local_languages', 'selected', [(int)$a['id']]);
    assert_eq(['en', 'si', 'ta'], property_languages($a));
    assert_eq(['en'], property_languages($b), 'other property');
    assert_eq('ta', resolve_lang($a, [], [], 'ta-LK,ta;q=0.9'));
    assert_eq('ඔබගේ විස්තර', with_lang('si', fn() => t('Your details')));
    assert_eq('{n} இரவுகள்', with_lang('ta', fn() => t('{n} nights')));
    $page = http('GET', '/' . $a['slug'] . '?lang=si')['body'];
    assert_contains('lang="si"', $page);
    act_as(owner_of($b), $b);
    assert_true(!str_contains(http('GET', '/dashboard/settings/website')['body'], 'සිංහල'), 'hidden while off');
}

/* ---------- /admin/features buttons ---------- */

function test_feature_buttons_and_ticking_a_property_save_at_once(): void
{
    [$p] = p8_fixture('p8-fb', 'PFB');
    [$q] = p8_fixture('p8-fc', 'PFC');
    act_as(op_admin());
    $page = http('GET', '/admin/features')['body'];
    assert_contains('name="mode" value="on"', $page);
    assert_contains('data-autosave', $page);
    assert_contains('data-feature-search', $page);
    // Ticking a property sends no button, only mode_default (set to "selected" by app.js).
    $r = http('POST', '/admin/features', ['feature' => 'experiences', 'mode_default' => 'selected', 'property_ids' => [(string)$p['id']]]);
    assert_eq('/admin/features#f-experiences', $r['location'] ?? '');
    assert_true(feature_on('experiences', (int)$p['id']));
    assert_true(!feature_on('experiences', (int)$q['id']), 'unticked property');
    http('POST', '/admin/features', ['feature' => 'experiences', 'mode' => 'off', 'mode_default' => 'selected', 'property_ids' => [(string)$p['id']]]);
    assert_true(!feature_on('experiences', (int)$p['id']), 'Off button wins');
    assert_status(400, http('POST', '/admin/features', ['feature' => 'experiences']));
}

/* ---------- booking pop-up ---------- */

function p8_framed(callable $fn)
{
    $_SERVER['HTTP_SEC_FETCH_DEST'] = 'iframe';
    try { return $fn(); } finally { unset($_SERVER['HTTP_SEC_FETCH_DEST'], $GLOBALS['__frame_ok']); }
}

function test_booking_page_can_be_framed_only_with_popup_on_and_never_the_dashboard(): void
{
    [$a] = p8_fixture('p8-pa', 'PPA');
    [$b] = p8_fixture('p8-pb', 'PPB');
    $csp = fn() => security_headers()['Content-Security-Policy'];
    // Off: framed requests still refuse framing.
    p8_framed(function () use ($a, $csp) {
        http('GET', '/' . $a['slug']);
        assert_contains("frame-ancestors 'none'", $csp());
    });
    save_feature('widget_popup', 'selected', [(int)$a['id']]);
    p8_framed(function () use ($a, $csp) {
        $page = http('GET', '/' . $a['slug']);
        assert_status(200, $page);
        assert_contains('data-embed=', $page['body']);
        assert_contains('frame-ancestors *', $csp());
        assert_true(!isset(security_headers()['X-Frame-Options']), 'no DENY');
    });
    p8_framed(function () use ($b, $csp) {
        http('GET', '/' . $b['slug']);
        assert_contains("frame-ancestors 'none'", $csp(), 'other property');
    });
    // Not inside a frame: normal page, no embed marker.
    $plain = http('GET', '/' . $a['slug']);
    assert_true(!str_contains($plain['body'], 'data-embed='), 'normal visit');
    assert_contains("frame-ancestors 'none'", $csp());
    // The dashboard is never framed.
    act_as(owner_of($a), $a);
    p8_framed(function () use ($csp) {
        http('GET', '/dashboard');
        assert_contains("frame-ancestors 'none'", $csp(), 'dashboard');
    });
}

function test_popup_cookie_check_and_widget_settings(): void
{
    [$a] = p8_fixture('p8-pc', 'PPC');
    save_feature('widget_popup', 'selected', [(int)$a['id']]);
    $_SESSION = [];
    $r = http('GET', '/' . $a['slug'] . '/embed-check');
    assert_eq(['ok' => false], json_decode($r['body'], true), 'cookie never came back');
    p8_framed(fn() => http('GET', '/' . $a['slug']));
    $r = http('GET', '/' . $a['slug'] . '/embed-check');
    assert_eq(['ok' => true], json_decode($r['body'], true));
    $w = json_decode(http('GET', '/widget/' . $a['slug'] . '.json')['body'], true);
    assert_true($w['popup'] === true, 'widget told pop-up is on');
    assert_contains('openPopup', http('GET', '/widget.js')['body']);
    act_as(owner_of($a), $a);
    assert_contains('data-target=&quot;popup&quot;', http('GET', '/dashboard/settings/widget')['body']);
}
