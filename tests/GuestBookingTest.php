<?php
declare(strict_types=1);

// The public booking flow through the real router: search → results → details → hold → review.

function guest_fixture(array $o = []): array
{
    $p = make_property(['slug' => 'hill-stay', 'name' => 'Hill Stay', 'code' => 'HLS'] + $o);
    $rt = make_room_type($p, 'Garden Room');
    $u = make_unit($p, $rt, 'Garden 1');
    return [$p, $rt, $u];
}

function stay_q(int $from = 10, int $nights = 2, array $extra = []): array
{
    return array_merge(['check_in' => date('Y-m-d', strtotime("+$from days")), 'check_out' => date('Y-m-d', strtotime('+' . ($from + $nights) . ' days')), 'adults' => '2', 'children' => '0'], $extra);
}

function guest_post(array $o = []): array
{
    return array_merge(['name' => 'Ana Perera', 'email' => 'Ana@Example.com', 'dial' => '94', 'phone' => '077 123 4567', 'country' => 'Sri Lanka', 'special_requests' => 'Late arrival', 'accept' => '1'], $o);
}

function test_booking_page_shows_search_then_results(): void
{
    [$p] = guest_fixture();
    $res = http('GET', '/hill-stay');
    assert_status(200, $res);
    assert_contains('Check availability', $res['body']);
    $res = http('GET', '/hill-stay?' . http_build_query(stay_q()));
    assert_status(200, $res);
    assert_contains('Garden Room', $res['body']);
    assert_contains('20,000.00', $res['body'], 'total for 2 nights');
    assert_contains('1 left', $res['body']);
    $res = http('GET', '/hill-stay?' . http_build_query(stay_q(-3)));
    assert_contains('in the past', $res['body']);
}

function test_sold_out_room_is_greyed_with_reason(): void
{
    [$p, $rt, $u] = guest_fixture();
    $q = stay_q();
    make_booking($p, $rt, $u, $q['check_in'], $q['check_out']);
    $body = http('GET', '/hill-stay?' . http_build_query($q))['body'];
    assert_contains('Sold out for these dates', $body);
    assert_contains('room-card off', $body);
}

function test_full_flow_creates_hold_and_review_page(): void
{
    [$p, $rt] = guest_fixture(['service_charge_percent' => '10.00', 'vat_percent' => '18.00', 'deposit_type' => 'percent', 'deposit_percent' => '30.00']);
    $q = stay_q() + ['qty' => [$rt => '1']];
    $res = http('GET', '/hill-stay/details?' . http_build_query($q));
    assert_status(200, $res);
    assert_contains('25,960.00', $res['body'], 'total with service charge and VAT');
    // Price fields from the browser are ignored.
    $res = http('POST', '/hill-stay/details?' . http_build_query($q), guest_post(['total' => '1.00', 'subtotal' => '1.00']));
    assert_status(302, $res);
    $b = row('SELECT * FROM bookings WHERE property_id = ?', [$p['id']]);
    assert_eq('/hill-stay/review/' . $b['manage_token'], $res['location']);
    assert_eq('25960.00', $b['total']);
    assert_eq('7788.00', $b['deposit_due']);
    assert_eq('ana@example.com', $b['guest_email']);
    assert_eq('+94 771234567', $b['guest_phone']);
    assert_eq(2, (int)val("SELECT COUNT(*) FROM availability_blocks WHERE booking_id = ? AND reason = 'booking_hold'", [$b['id']]));
    $res = http('GET', $res['location']);
    assert_status(200, $res);
    assert_contains($b['reference'], $res['body']);
    assert_contains('data-countdown', $res['body']);
    assert_contains('7,788.00', $res['body']);
}

function test_details_form_validation_and_terms(): void
{
    [$p, $rt] = guest_fixture();
    $q = stay_q() + ['qty' => [$rt => '1']];
    $res = http('POST', '/hill-stay/details?' . http_build_query($q), guest_post(['accept' => '', 'email' => 'nope', 'phone' => '12']));
    assert_status(200, $res);
    assert_contains('accept the terms', $res['body']);
    assert_contains('valid email', $res['body']);
    assert_contains('valid phone', $res['body']);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM bookings'));
}

function test_details_rejects_too_many_rooms_or_guests(): void
{
    [$p, $rt] = guest_fixture();
    $res = http('GET', '/hill-stay/details?' . http_build_query(stay_q() + ['qty' => [$rt => '3']]));
    assert_status(302, $res, 'more rooms than are free');
    $res = http('GET', '/hill-stay/details?' . http_build_query(stay_q(10, 2, ['adults' => '5']) + ['qty' => [$rt => '1']]));
    assert_status(302, $res, 'party does not fit');
    assert_contains('don\'t fit', implode(' ', array_column($_SESSION['flash'] ?? [], 'msg')));
}

function test_room_taken_before_submit_sends_guest_back_to_results(): void
{
    [$p, $rt, $u] = guest_fixture();
    $q = stay_q();
    $url = '/hill-stay/details?' . http_build_query($q + ['qty' => [$rt => '1']]);
    assert_status(200, http('GET', $url));
    make_booking($p, $rt, $u, $q['check_in'], $q['check_out'], 'pending', date('Y-m-d H:i:s', time() + 900));
    $res = http('POST', $url, guest_post());
    assert_status(302, $res);
    assert_eq('/hill-stay?' . http_build_query($q), $res['location']);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM bookings'), 'no second booking');
}

function test_expired_hold_shows_search_again(): void
{
    [$p, $rt] = guest_fixture();
    $q = stay_q();
    http('POST', '/hill-stay/details?' . http_build_query($q + ['qty' => [$rt => '1']]), guest_post());
    $b = row('SELECT * FROM bookings');
    q('UPDATE bookings SET hold_expires_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 5), $b['id']]);
    $body = http('GET', '/hill-stay/review/' . $b['manage_token'])['body'];
    assert_contains('This hold has ended', $body);
    assert_not_contains('data-countdown', $body);
}

function test_custom_domain_serves_the_flow(): void
{
    [$p, $rt] = guest_fixture();
    insert('property_domains', ['property_id' => $p['id'], 'domain' => 'book.hillstay.com', 'verified_at' => now(), 'created_at' => now()]);
    $q = stay_q();
    assert_contains('Garden Room', http('GET', '/?' . http_build_query($q), [], 'book.hillstay.com')['body']);
    $res = http('POST', '/details?' . http_build_query($q + ['qty' => [$rt => '1']]), guest_post(), 'book.hillstay.com');
    assert_status(302, $res);
    assert_true(str_starts_with((string)$res['location'], '/review/'));
    assert_status(200, http('GET', $res['location'], [], 'book.hillstay.com'));
    assert_status(404, http('GET', '/details/x', [], 'book.hillstay.com'));
}

function test_review_link_is_isolated_between_properties(): void
{
    [$a, $rt] = guest_fixture();
    $b = make_property(['slug' => 'other-place', 'name' => 'Other Place']);
    http('POST', '/hill-stay/details?' . http_build_query(stay_q() + ['qty' => [$rt => '1']]), guest_post());
    $token = val('SELECT manage_token FROM bookings');
    assert_status(200, http('GET', "/hill-stay/review/$token"));
    assert_status(404, http('GET', "/other-place/review/$token"));
    assert_status(404, http('GET', '/hill-stay/review/' . str_repeat('a', 48)));
    // Another property's room type id in the selection is ignored.
    $rtB = make_room_type($b, 'Other Room');
    make_unit($b, $rtB);
    assert_status(302, http('GET', '/hill-stay/details?' . http_build_query(stay_q(20) + ['qty' => [$rtB => '1']])));
}

function test_widget_script_and_settings(): void
{
    [$p] = guest_fixture(['primary_color' => '#123456']);
    $js = http('GET', '/widget.js');
    assert_status(200, $js);
    assert_contains('application/javascript', $js['headers']['Content-Type']);
    assert_contains('https://booking.test', $js['body']);
    $j = http('GET', '/widget/hill-stay.json');
    assert_status(200, $j);
    $data = json_decode($j['body'], true);
    assert_eq('#123456', $data['primary']);
    assert_eq('https://booking.test/hill-stay', $data['url']);
    assert_status(404, http('GET', '/widget/nope.json'));
    act_as(owner_of($p), $p);
    $s = http('GET', '/dashboard/settings/widget');
    assert_status(200, $s);
    assert_contains('data-property=&quot;hill-stay&quot;', $s['body']);
}
