<?php
declare(strict_types=1);

// Phase 4: guest emails, guest records, enquiries and quotes, checkout recovery.

function gg_fixture(string $slug = 'gg-stay'): array
{
    $p = make_property(['slug' => $slug, 'name' => 'GG ' . $slug, 'code' => strtoupper(substr(str_replace('-', '', $slug), -3))]);
    $rt = make_room_type($p, 'Garden Room');
    $u = make_unit($p, $rt, 'Garden 1');
    return [$p, $rt, $u];
}

function gg_days(int $n): string { return date('Y-m-d', strtotime("+$n days")); }

function gg_mails(string $template): array { return rows('SELECT * FROM email_log WHERE template = ? ORDER BY id', [$template]); }

function gg_messages_on(array $p, string $kind, int $days): void
{
    q('INSERT INTO guest_message_settings (property_id, kind, is_enabled, days, updated_at) VALUES (?, ?, 1, ?, ?)', [$p['id'], $kind, $days, now()]);
}

/* ---------- guest emails ---------- */

function test_pre_arrival_email_is_sent_once_and_only_when_switched_on(): void
{
    [$p, $rt, $u] = gg_fixture();
    $bid = make_booking($p, $rt, $u, gg_days(2), gg_days(4));
    gg_messages_on($p, 'pre_arrival', 3);
    assert_eq(0, send_guest_messages(), 'feature off: nothing');
    save_feature('guest_messages', 'on', []);
    assert_eq(1, send_guest_messages());
    assert_eq(0, send_guest_messages(), 'never twice');
    $m = gg_mails('guest_pre_arrival');
    assert_eq(1, count($m));
    assert_eq($bid, (int)$m[0]['booking_id']);
    assert_contains('coming up', $m[0]['subject']);
}

function test_guest_emails_skip_test_ota_far_and_switched_off_kinds(): void
{
    [$p, $rt, $u] = gg_fixture();
    save_feature('guest_messages', 'on', []);
    $far = make_booking($p, $rt, $u, gg_days(20), gg_days(22));
    $test = make_booking($p, $rt, $u, gg_days(2), gg_days(3));
    q('UPDATE bookings SET is_test = 1 WHERE id = ?', [$test]);
    $ota = make_booking($p, $rt, $u, gg_days(3), gg_days(4));
    q("UPDATE bookings SET source = 'ota' WHERE id = ?", [$ota]);
    assert_eq(0, send_guest_messages(), 'nothing switched on');
    gg_messages_on($p, 'pre_arrival', 3);
    assert_eq(0, send_guest_messages(), 'test, OTA and far-off bookings never get it');
}

function test_balance_reminder_only_when_something_is_left_to_pay(): void
{
    [$p, $rt, $u] = gg_fixture();
    save_feature('guest_messages', 'on', []);
    gg_messages_on($p, 'balance_due', 7);
    $paid = make_booking($p, $rt, $u, gg_days(3), gg_days(4));
    $owing = make_booking($p, $rt, $u, gg_days(5), gg_days(6));
    q("UPDATE bookings SET total = '100.00', amount_paid = '100.00' WHERE id = ?", [$paid]);
    q("UPDATE bookings SET total = '100.00', amount_paid = '30.00' WHERE id = ?", [$owing]);
    assert_eq(1, send_guest_messages());
    $m = gg_mails('guest_balance_due');
    assert_eq($owing, (int)$m[0]['booking_id']);
    assert_contains('70.00', $m[0]['html']);
}

function test_post_stay_email_has_unsubscribe_that_stops_it(): void
{
    [$p, $rt, $u] = gg_fixture();
    save_feature('guest_messages', 'on', []);
    gg_messages_on($p, 'post_stay', 1);
    $b1 = make_booking($p, $rt, $u, gg_days(-5), gg_days(-2), 'checked_out');
    guest_link((int)$p['id'], $b1);
    assert_eq(1, send_guest_messages());
    $html = gg_mails('guest_post_stay')[0]['html'];
    assert_true((bool)preg_match('#/unsubscribe/([a-f0-9]{48})#', $html, $m), 'unsubscribe link');
    $res = http('GET', '/gg-stay/unsubscribe/' . $m[1]);
    assert_status(200, $res);
    http('POST', '/gg-stay/unsubscribe/' . $m[1], []);
    assert_true(val('SELECT unsubscribed_at FROM guests WHERE unsub_token = ?', [$m[1]]) !== null);
    // Same guest, another stay: no more thank-you email.
    $b2 = make_booking($p, $rt, $u, gg_days(-12), gg_days(-6), 'checked_out');
    q('UPDATE bookings SET guest_email = (SELECT guest_email FROM (SELECT guest_email FROM bookings WHERE id = ?) x) WHERE id = ?', [$b1, $b2]);
    guest_link((int)$p['id'], $b2);
    assert_eq(0, send_guest_messages());
    assert_status(404, http('GET', '/gg-stay/unsubscribe/' . str_repeat('ab', 24)));
}

function test_owner_text_is_filled_in_at_sending_time(): void
{
    [$p, $rt, $u] = gg_fixture();
    save_feature('guest_messages', 'on', []);
    q("INSERT INTO guest_message_settings (property_id, kind, is_enabled, days, subject, body, updated_at) VALUES (?, 'pre_arrival', 1, 3, 'See you, {guest_name}', 'Ref {reference}', ?)", [$p['id'], now()]);
    $bid = make_booking($p, $rt, $u, gg_days(1), gg_days(2));
    q("UPDATE bookings SET guest_name = 'Renamed Later' WHERE id = ?", [$bid]);
    send_guest_messages();
    $m = gg_mails('guest_pre_arrival')[0];
    assert_eq('See you, Renamed Later', $m['subject']);
    assert_contains(val('SELECT reference FROM bookings WHERE id = ?', [$bid]), $m['html']);
}

function test_message_settings_page_needs_permission_and_flag(): void
{
    [$p] = gg_fixture();
    $owner = owner_of($p);
    act_as($owner, $p);
    assert_status(404, http('GET', '/dashboard/settings/messages'), 'flag off');
    save_feature('guest_messages', 'on', []);
    assert_status(200, http('GET', '/dashboard/settings/messages'));
    $res = http('POST', '/dashboard/settings/messages', ['pre_arrival_on' => '1', 'pre_arrival_days' => '2', 'pre_arrival_subject' => '', 'pre_arrival_body' => '',
        'balance_due_days' => '7', 'balance_due_subject' => '', 'balance_due_body' => '', 'post_stay_days' => '99', 'post_stay_subject' => '', 'post_stay_body' => '']);
    assert_contains('0 to 60', $res['body'], 'bad days refused');
    assert_eq(0, (int)val('SELECT COUNT(*) FROM guest_message_settings'));
    $desk = make_user();
    add_member($p, $desk, 'front_desk');
    act_as($desk, $p);
    assert_status(403, http('GET', '/dashboard/settings/messages'));
}

/* ---------- guest records ---------- */

function test_guest_records_are_per_property_and_by_email(): void
{
    [$a, $rt, $u] = gg_fixture('gg-a');
    [$b, $rt2, $u2] = gg_fixture('gg-b');
    $x1 = make_booking($a, $rt, $u, gg_days(5), gg_days(6));
    $x2 = make_booking($a, $rt, $u, gg_days(8), gg_days(9));
    $y = make_booking($b, $rt2, $u2, gg_days(5), gg_days(6));
    q("UPDATE bookings SET guest_email = 'Same@Example.com' WHERE id IN (?, ?, ?)", [$x1, $x2, $y]);
    q("UPDATE bookings SET guest_email = 'same@example.com ' WHERE id = ?", [$x2]);
    $g1 = guest_link((int)$a['id'], $x1);
    assert_eq($g1, guest_link((int)$a['id'], $x2), 'same email, same property: one record');
    $g3 = guest_link((int)$b['id'], $y);
    assert_true($g3 !== $g1, 'another property: its own record');
    q("UPDATE bookings SET guest_email = '' WHERE id = ?", [$x1]);
    assert_eq(null, guest_link((int)$a['id'], $x1), 'no email: no record');
}

function test_guest_pages_are_tenant_isolated_and_take_notes(): void
{
    [$a, $rt, $u] = gg_fixture('gg-a');
    [$b, $rt2, $u2] = gg_fixture('gg-b');
    save_feature('guest_crm', 'on', []);
    $ga = guest_link((int)$a['id'], make_booking($a, $rt, $u, gg_days(5), gg_days(6)));
    $gb = guest_link((int)$b['id'], make_booking($b, $rt2, $u2, gg_days(5), gg_days(6)));
    act_as(owner_of($a), $a);
    assert_status(200, http('GET', '/dashboard/guests'));
    assert_status(200, http('GET', '/dashboard/guests/' . $ga));
    assert_status(404, http('GET', '/dashboard/guests/' . $gb), 'other property hidden');
    http('POST', '/dashboard/guests/' . $gb, ['body' => 'sneaky']);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM guest_notes'));
    http('POST', '/dashboard/guests/' . $ga, ['body' => 'Likes the garden room']);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM guest_notes WHERE property_id = ? AND guest_id = ?', [$a['id'], $ga]));
    http('POST', '/dashboard/guests/' . $ga, ['body' => '']);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM guest_notes'), 'empty note refused');
}

/* ---------- enquiries and quotes ---------- */

function gg_enquiry(array $o = []): array
{
    return array_merge(['name' => 'Nimal Silva', 'email' => 'nimal@example.com', 'phone' => '', 'check_in' => gg_days(10), 'check_out' => gg_days(12),
        'adults' => '2', 'children' => '0', 'message' => 'Do you have a cot?', 'website' => ''], $o);
}

function test_enquiry_form_validates_catches_bots_and_limits(): void
{
    [$p] = gg_fixture();
    assert_eq(404, http('POST', '/gg-stay/enquiry', gg_enquiry())['status'], 'flag off');
    save_feature('enquiries', 'on', []);
    http('POST', '/gg-stay/enquiry', gg_enquiry(['email' => 'bad']));
    assert_eq(0, (int)val('SELECT COUNT(*) FROM enquiries'), 'invalid email refused');
    http('POST', '/gg-stay/enquiry', gg_enquiry(['website' => 'spam.example']));
    assert_eq(0, (int)val('SELECT COUNT(*) FROM enquiries'), 'bot dropped');
    for ($i = 0; $i < 4; $i++) http('POST', '/gg-stay/enquiry', gg_enquiry(['email' => "n$i@example.com"]));
    assert_eq(3, (int)val('SELECT COUNT(*) FROM enquiries'), 'three an hour per address');
}

function test_quote_books_at_the_agreed_price_without_reserving_first(): void
{
    [$p, $rt] = gg_fixture();
    save_feature('enquiries', 'on', []);
    q("UPDATE room_types SET base_rate = '200.00' WHERE id = ?", [$rt]);
    [$eid] = create_enquiry($p, gg_enquiry(), '10.0.0.1');
    act_as(owner_of($p), $p);
    $res = http('POST', '/dashboard/enquiries/' . $eid, ['do' => 'quote', 'check_in' => gg_days(10), 'check_out' => gg_days(12), 'adults' => '2', 'children' => '0',
        'qty' => [(string)$rt => '1'], 'total' => '300', 'valid_days' => '3', 'note' => 'Cot included']);
    assert_status(302, $res);
    $qt = row('SELECT * FROM quotes');
    assert_eq('300.00', $qt['total']);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM availability_blocks'), 'nothing reserved by a quote');
    assert_eq(1, count(gg_mails('guest_quote')));
    act_as(null);
    assert_status(200, http('GET', '/gg-stay/quote/' . $qt['token']));
    http('POST', '/gg-stay/quote/' . $qt['token'], []);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM bookings'), 'terms must be accepted');
    $res = http('POST', '/gg-stay/quote/' . $qt['token'], ['accept' => '1']);
    assert_status(302, $res);
    $b = row('SELECT * FROM bookings');
    assert_eq('300.00', $b['total']);
    assert_eq('Quote #' . $qt['id'], $b['override_reason']);
    assert_eq('booked', val('SELECT status FROM enquiries WHERE id = ?', [$eid]));
    http('POST', '/gg-stay/quote/' . $qt['token'], ['accept' => '1']);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM bookings'), 'second click returns the same booking');
}

function test_expired_or_withdrawn_quote_cannot_be_booked(): void
{
    [$p, $rt] = gg_fixture();
    save_feature('enquiries', 'on', []);
    [$eid] = create_enquiry($p, gg_enquiry(), '10.0.0.1');
    $e = row('SELECT * FROM enquiries WHERE id = ?', [$eid]);
    act_as(owner_of($p), $p);
    [$row] = quote_from_form($p, $e, ['check_in' => gg_days(10), 'check_out' => gg_days(12), 'adults' => '2', 'children' => '0', 'qty' => [$rt => '1'], 'total' => '300', 'valid_days' => '3']);
    $qt = send_quote($p, $e, $row);
    q('UPDATE quotes SET expires_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 60), $qt['id']]);
    act_as(null);
    http('POST', '/gg-stay/quote/' . $qt['token'], ['accept' => '1']);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM bookings'));
    assert_contains('ended', http('GET', '/gg-stay/quote/' . $qt['token'])['body']);
    [, $err] = quote_from_form($p, $e, ['check_in' => gg_days(10), 'check_out' => gg_days(12), 'adults' => '2', 'children' => '0', 'qty' => [], 'total' => '-1', 'valid_days' => '99']);
    assert_true(isset($err['qty'], $err['total'], $err['valid_days']));
}

function test_enquiries_are_tenant_isolated(): void
{
    [$a] = gg_fixture('gg-a');
    [$b, $rtb] = gg_fixture('gg-b');
    save_feature('enquiries', 'on', []);
    [$eb] = create_enquiry($b, gg_enquiry(), '10.0.0.9');
    act_as(owner_of($a), $a);
    assert_status(200, http('GET', '/dashboard/enquiries'));
    assert_status(404, http('GET', '/dashboard/enquiries/' . $eb));
    http('POST', '/dashboard/enquiries/' . $eb, ['do' => 'close']);
    assert_eq('new', val('SELECT status FROM enquiries WHERE id = ?', [$eb]));
}

/* ---------- checkout recovery ---------- */

function test_recovery_email_once_only_with_consent_and_not_after_booking(): void
{
    [$p, $rt, $u] = gg_fixture();
    save_feature('checkout_recovery', 'on', []);
    $mk = function (string $email, int $consent) use ($p, $rt, $u) {
        $id = make_booking($p, $rt, $u, gg_days(20), gg_days(22), 'expired');
        q('DELETE FROM availability_blocks WHERE booking_id = ?', [$id]);
        q('UPDATE bookings SET guest_email = ?, recovery_consent = ?, hold_expires_at = ?, created_at = ? WHERE id = ?',
            [$email, $consent, date('Y-m-d H:i:s', time() - 3600), date('Y-m-d H:i:s', time() - 5000), $id]);
        return $id;
    };
    $yes = $mk('yes@example.com', 1);
    $mk('no@example.com', 0);
    $booked = $mk('booked@example.com', 1);
    $later = make_booking($p, $rt, $u, gg_days(30), gg_days(31));
    q("UPDATE bookings SET guest_email = 'booked@example.com' WHERE id = ?", [$later]);
    assert_eq(1, send_checkout_recoveries());
    assert_eq(0, send_checkout_recoveries(), 'once only');
    $m = gg_mails('guest_recovery');
    assert_eq(1, count($m));
    assert_eq('yes@example.com', $m[0]['to_email']);
    assert_contains('check_in=' . gg_days(20), $m[0]['html'], 'link reruns the search');
    $mk('yes@example.com', 1);
    assert_eq(0, send_checkout_recoveries(), 'not again within 7 days');
    unset($yes, $booked);
}

function test_recovery_needs_the_flag(): void
{
    [$p, $rt, $u] = gg_fixture();
    $id = make_booking($p, $rt, $u, gg_days(20), gg_days(22), 'expired');
    q('UPDATE bookings SET recovery_consent = 1, hold_expires_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 3600), $id]);
    assert_eq(0, send_checkout_recoveries());
    assert_eq(null, val('SELECT recovery_sent_at FROM bookings WHERE id = ?', [$id]));
}
