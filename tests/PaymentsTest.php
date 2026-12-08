<?php
declare(strict_types=1);

// Session 4: gateways, PayHere notify, pay at property, emails, cancellation, manual bookings, bookings screen.

const PH_MERCHANT = '1211149';
const PH_SECRET = 'test-merchant-secret-XYZ';

function make_gateway(array $p, string $provider, array $config = [], array $secrets = [], int $enabled = 1, string $mode = 'sandbox'): void
{
    insert('property_payment_gateways', ['property_id' => $p['id'], 'provider' => $provider, 'config' => e_json($config),
        'secrets' => $secrets ? encrypt_secret(e_json($secrets), gateway_secret_context((int)$p['id'], $provider)) : null,
        'mode' => $mode, 'is_enabled' => $enabled, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
}

function pay_fixture(array $o = []): array
{
    $p = make_property(['slug' => 'pay-stay', 'name' => 'Pay Stay', 'code' => 'PAY', 'email' => 'owner@paystay.test', 'deposit_type' => 'percent', 'deposit_percent' => '50.00'] + $o);
    $rt = make_room_type($p, 'Garden Room');
    $u = make_unit($p, $rt, 'Garden 1');
    make_gateway($p, 'payhere', ['merchant_id' => PH_MERCHANT], ['merchant_secret' => PH_SECRET]);
    return [$p, $rt, $u];
}

function pay_hold(array $p, int $rt, int $from = 10, int $nights = 2): array
{
    [$search] = validate_search($p, ['check_in' => date('Y-m-d', strtotime("+$from days")), 'check_out' => date('Y-m-d', strtotime('+' . ($from + $nights) . ' days')), 'adults' => '2', 'children' => '0']);
    return create_hold($p, $search, [$rt => 1], ['name' => 'Ana Perera', 'email' => 'ana@example.com', 'phone' => '+94 771234567', 'country' => 'Sri Lanka', 'special_requests' => null]);
}

function ph_notify(array $b, string $status = '2', ?string $amount = null, string $currency = 'LKR', string $paymentId = '320025071278', string $secret = PH_SECRET, string $merchant = PH_MERCHANT): array
{
    $amount ??= number_format((float)$b['deposit_due'], 2, '.', '');
    $post = ['merchant_id' => $merchant, 'order_id' => $b['reference'], 'payment_id' => $paymentId, 'payhere_amount' => $amount, 'payhere_currency' => $currency,
        'status_code' => $status, 'method' => 'VISA', 'md5sig' => PayHereGateway::notifySignature($merchant, $b['reference'], $amount, $currency, $status, $secret)];
    $_SESSION = [];
    return http('POST', '/payments/payhere/notify', $post + ['_token' => '']);
}

function blocks_of(array $b): array { return rows('SELECT reason, hold_expires_at FROM availability_blocks WHERE property_id = ? AND booking_id = ?', [$b['property_id'], $b['id']]); }

function test_payhere_checkout_hash_matches_docs_formula(): void
{
    $h = PayHereGateway::checkoutHash('1211149', 'ORD-1', '1000', 'LKR', 'secret');
    assert_eq(strtoupper(md5('1211149ORD-11000.00LKR' . strtoupper(md5('secret')))), $h);
    assert_eq(strtoupper(md5('1211149ORD-11000.00LKR2' . strtoupper(md5('secret')))), PayHereGateway::notifySignature('1211149', 'ORD-1', '1000.00', 'LKR', '2', 'secret'));
}

function test_review_offers_gateways_and_redirects_to_payhere_without_secret(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    $res = http('GET', '/pay-stay/review/' . $b['manage_token']);
    assert_contains('PayHere', $res['body']);
    assert_contains('name="gateway"', $res['body']);
    $res = http('POST', '/pay-stay/review/' . $b['manage_token'], ['gateway' => 'payhere']);
    assert_status(200, $res);
    assert_contains(PayHereGateway::SANDBOX_URL, $res['body']);
    assert_contains('name="hash"', $res['body']);
    assert_contains('value="' . $b['reference'] . '"', $res['body']);
    assert_not_contains(PH_SECRET, $res['body']);
    assert_contains('/payments/payhere/notify', $res['body']);
    assert_eq('pending', reload_booking($b)['status'], 'starting checkout never confirms');
}

function test_no_checkout_gateway_shows_contact_block(): void
{
    $p = make_property(['slug' => 'no-gw', 'code' => 'NOG', 'phone' => '+94 11 222 3333']);
    $rt = make_room_type($p, 'Room');
    make_unit($p, $rt, 'R1');
    make_gateway($p, 'stripe', [], [], 1, 'live');
    $b = pay_hold($p, $rt);
    $body = http('GET', '/no-gw/review/' . $b['manage_token'])['body'];
    assert_contains('Contact us with your reference', $body);
    assert_not_contains('name="gateway"', $body);
}

function test_valid_notify_confirms_books_nights_and_emails_voucher(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    $res = ph_notify($b);
    assert_status(200, $res);
    $b = reload_booking($b);
    assert_eq('confirmed', $b['status']);
    assert_eq('deposit_paid', $b['payment_status']);
    assert_eq($b['deposit_due'], $b['amount_paid']);
    assert_eq(['booked', 'booked'], array_column(blocks_of($b), 'reason'));
    $pay = row('SELECT * FROM payments WHERE booking_id = ?', [$b['id']]);
    assert_eq('success', $pay['status']);
    assert_true(str_contains((string)$pay['raw_payload'], '320025071278'), 'raw payload kept');
    assert_false(str_contains((string)$pay['raw_payload'], PayHereGateway::notifySignature(PH_MERCHANT, $b['reference'], $b['deposit_due'], 'LKR', '2', PH_SECRET)), 'signature not stored');
    $guest = array_values(array_filter($GLOBALS['__mail'], fn($m) => $m['to'] === 'ana@example.com'));
    assert_eq(1, count($guest));
    assert_eq('application/pdf', $guest[0]['attachments'][0][1]);
    assert_true(str_starts_with($guest[0]['attachments'][0][2], '%PDF'), 'voucher is a PDF');
    assert_eq(1, count(array_filter($GLOBALS['__mail'], fn($m) => $m['to'] === 'owner@paystay.test')), 'owner alert');
    assert_eq(2, (int)val("SELECT COUNT(*) FROM email_log WHERE booking_id = ? AND status = 'sent'", [$b['id']]));
}

function test_notify_is_idempotent(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    ph_notify($b);
    $mails = count($GLOBALS['__mail']);
    $res = ph_notify($b);
    assert_status(200, $res);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM payments WHERE booking_id = ?', [$b['id']]));
    assert_eq($b['deposit_due'], reload_booking($b)['amount_paid'], 'not counted twice');
    assert_eq($mails, count($GLOBALS['__mail']), 'no second email');
}

function test_notify_with_bad_signature_or_wrong_merchant_is_rejected(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    assert_status(400, ph_notify($b, '2', null, 'LKR', '1', 'wrong-secret'));
    assert_status(400, ph_notify($b, '2', null, 'LKR', '1', PH_SECRET, '9999999'));
    assert_status(404, http('POST', '/payments/payhere/notify', ['order_id' => 'NOPE-0000-AAAA', '_token' => '']));
    assert_eq('pending', reload_booking($b)['status']);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM payments'));
}

function test_notify_signed_with_another_propertys_secret_is_rejected(): void
{
    [$p, $rt] = pay_fixture();
    $other = make_property(['slug' => 'other', 'code' => 'OTH']);
    make_gateway($other, 'payhere', ['merchant_id' => '7777777'], ['merchant_secret' => 'other-secret']);
    $b = pay_hold($p, $rt);
    assert_status(400, ph_notify($b, '2', null, 'LKR', '1', 'other-secret', '7777777'));
    assert_eq('pending', reload_booking($b)['status']);
}

function test_amount_or_currency_mismatch_becomes_payment_conflict(): void
{
    [$p, $rt] = pay_fixture();
    make_user(['email' => 'admin@tdd.test', 'is_super_admin' => 1]);
    $b = pay_hold($p, $rt);
    assert_status(200, ph_notify($b, '2', '1.00'));
    $b2 = reload_booking($b);
    assert_eq('payment_conflict', $b2['status']);
    assert_eq('rejected', val('SELECT status FROM payments WHERE booking_id = ?', [$b['id']]));
    assert_true((bool)array_filter($GLOBALS['__mail'], fn($m) => $m['to'] === 'admin@tdd.test'), 'super admin alerted');
    $c = pay_hold($p, $rt, 40);
    ph_notify($c, '2', null, 'USD', '555');
    assert_eq('payment_conflict', reload_booking($c)['status']);
}

function test_late_notify_after_expiry_confirms_if_free_else_conflict(): void
{
    [$p, $rt, $u] = pay_fixture();
    // Still free: confirmed.
    $b = pay_hold($p, $rt);
    q('UPDATE bookings SET hold_expires_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 60), $b['id']]);
    q('UPDATE availability_blocks SET hold_expires_at = ? WHERE booking_id = ?', [date('Y-m-d H:i:s', time() - 60), $b['id']]);
    expire_holds();
    assert_eq('expired', reload_booking($b)['status']);
    ph_notify(reload_booking($b), '2', null, 'LKR', 'late-1');
    assert_eq('confirmed', reload_booking($b)['status']);

    // Taken by someone else meanwhile: payment_conflict, money recorded, alert sent.
    $c = pay_hold($p, $rt, 30);
    q('UPDATE bookings SET hold_expires_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 60), $c['id']]);
    q('UPDATE availability_blocks SET hold_expires_at = ? WHERE booking_id = ?', [date('Y-m-d H:i:s', time() - 60), $c['id']]);
    expire_holds();
    make_booking($p, $rt, $u, $c['check_in'], $c['check_out']);
    $GLOBALS['__mail'] = [];
    ph_notify(reload_booking($c), '2', null, 'LKR', 'late-2');
    $c = reload_booking($c);
    assert_eq('payment_conflict', $c['status']);
    assert_eq($c['deposit_due'], $c['amount_paid']);
    assert_true((bool)array_filter($GLOBALS['__mail'], fn($m) => str_contains($m['subject'], 'Payment conflict')), 'conflict alert');
    assert_eq(1, (int)val("SELECT COUNT(*) FROM activity_logs WHERE action = 'payment.conflict'"));
}

function test_failed_or_cancelled_notify_releases_dates(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    ph_notify($b, '-2', null, 'LKR', 'f1');
    assert_eq('expired', reload_booking($b)['status']);
    assert_eq([], blocks_of($b));
    $c = pay_hold($p, $rt);
    ph_notify($c, '0', null, 'LKR', 'p1');
    assert_eq('pending', reload_booking($c)['status'], 'pending notify changes nothing');
}

function test_return_page_and_status_never_confirm(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    $res = http('GET', '/pay-stay/payment/' . $b['manage_token'] . '?order_id=' . $b['reference'] . '&status_code=2');
    assert_status(200, $res);
    assert_contains('Checking your payment', $res['body']);
    $res = http('GET', '/pay-stay/status/' . $b['manage_token']);
    assert_eq(['status' => 'pending', 'label' => 'Pending', 'final' => false], json_decode($res['body'], true));
    assert_eq('pending', reload_booking($b)['status']);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM payments'));
}

function test_cancel_url_releases_the_hold(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    $res = http('GET', '/pay-stay/cancel/' . $b['manage_token']);
    assert_status(302, $res);
    assert_eq('expired', reload_booking($b)['status']);
    assert_eq([], blocks_of($b));
}

function test_pay_at_property_waits_for_approval_then_owner_approves(): void
{
    [$p, $rt] = pay_fixture();
    make_gateway($p, 'pay_at_property');
    $b = pay_hold($p, $rt);
    $res = http('POST', '/pay-stay/review/' . $b['manage_token'], ['gateway' => 'pay_at_property']);
    assert_eq('/pay-stay/manage/' . $b['manage_token'], $res['location']);
    $b = reload_booking($b);
    assert_eq('pending', $b['status']);
    assert_eq(1, (int)$b['awaiting_approval']);
    assert_eq([null, null], array_column(blocks_of($b), 'hold_expires_at'), 'dates kept without expiry');
    expire_holds();
    assert_eq('pending', reload_booking($b)['status'], 'not expired by cron');
    assert_contains('Awaiting approval', http('GET', '/pay-stay/manage/' . $b['manage_token'])['body']);

    $front = make_user();
    add_member($p, $front, 'front_desk');
    act_as($front, $p);
    $res = http('POST', '/dashboard/bookings/' . $b['id'], ['do' => 'approve']);
    assert_status(302, $res);
    $b = reload_booking($b);
    assert_eq('confirmed', $b['status']);
    assert_eq('pay_at_property', $b['payment_method']);
    assert_eq(['booked', 'booked'], array_column(blocks_of($b), 'reason'));
}

function test_pay_at_property_auto_confirms_when_switched_on(): void
{
    [$p, $rt] = pay_fixture(['auto_confirm_pay_at_property' => 1]);
    make_gateway($p, 'pay_at_property');
    $b = pay_hold($p, $rt);
    http('POST', '/pay-stay/review/' . $b['manage_token'], ['gateway' => 'pay_at_property']);
    assert_eq('confirmed', reload_booking($b)['status']);
}

function test_guest_cancel_from_manage_page_releases_dates(): void
{
    [$p, $rt] = pay_fixture(['guest_cancel_days' => 3]);
    $b = pay_hold($p, $rt);
    ph_notify($b);
    $res = http('GET', '/pay-stay/manage/' . $b['manage_token']);
    assert_contains('Cancel this booking', $res['body']);
    assert_contains('Download voucher', $res['body']);
    assert_eq('application/pdf', http('GET', '/pay-stay/manage/' . $b['manage_token'] . '/voucher')['headers']['Content-Type']);
    http('POST', '/pay-stay/manage/' . $b['manage_token'], ['action' => 'cancel', 'reason' => 'Plans changed']);
    $b = reload_booking($b);
    assert_eq('cancelled', $b['status']);
    assert_eq('guest', $b['cancelled_by']);
    assert_eq([], blocks_of($b));
    // Too close to check-in: no online cancel.
    $c = pay_hold($p, $rt, 2);
    ph_notify($c, '2', null, 'LKR', 'x2');
    http('POST', '/pay-stay/manage/' . $c['manage_token'], ['action' => 'cancel']);
    assert_eq('confirmed', reload_booking($c)['status']);
}

function test_manual_booking_uses_engine_price_and_logs_override(): void
{
    [$p, $rt] = pay_fixture(['vat_percent' => '18.00']);
    $owner = owner_of($p);
    act_as($owner, $p);
    $in = date('Y-m-d', strtotime('+20 days'));
    $out = date('Y-m-d', strtotime('+22 days'));
    $post = ['check_in' => $in, 'check_out' => $out, 'adults' => '2', 'children' => '0', 'qty' => [$rt => '1'], 'name' => 'Walk In', 'phone' => '0771234567', 'email' => '', 'country' => 'Sri Lanka', 'go' => 'save'];
    $res = http('POST', '/dashboard/bookings/new', $post);
    assert_status(302, $res);
    $b = row('SELECT * FROM bookings WHERE property_id = ? ORDER BY id DESC LIMIT 1', [$p['id']]);
    assert_eq('manual', $b['source']);
    assert_eq('confirmed', $b['status']);
    assert_eq('23600.00', $b['total'], '2 × 10,000 + 18% VAT');
    assert_eq('23600.00', $b['balance_due']);

    $res = http('POST', '/dashboard/bookings/new', ['check_in' => date('Y-m-d', strtotime('+30 days')), 'check_out' => date('Y-m-d', strtotime('+31 days')), 'override_total' => '9000', 'override_reason' => 'Returning guest'] + $post);
    $c = row('SELECT * FROM bookings WHERE property_id = ? ORDER BY id DESC LIMIT 1', [$p['id']]);
    assert_eq('9000.00', $c['total']);
    assert_eq('Returning guest', $c['override_reason']);
    $log = row("SELECT meta FROM activity_logs WHERE action = 'booking.price_override'");
    assert_contains('11800', $log['meta'], 'engine price logged');

    // Same dates again: refused (no double booking).
    $res = http('POST', '/dashboard/bookings/new', $post);
    assert_status(200, $res);
    assert_contains('sold out', $res['body']);
}

function test_front_desk_cannot_override_price(): void
{
    [$p, $rt] = pay_fixture();
    $front = make_user();
    add_member($p, $front, 'front_desk');
    act_as($front, $p);
    http('POST', '/dashboard/bookings/new', ['check_in' => date('Y-m-d', strtotime('+20 days')), 'check_out' => date('Y-m-d', strtotime('+21 days')), 'adults' => '2', 'children' => '0',
        'qty' => [$rt => '1'], 'name' => 'Walk In', 'phone' => '0771234567', 'country' => 'Sri Lanka', 'override_total' => '1', 'override_reason' => 'Friend', 'go' => 'save']);
    $b = row('SELECT * FROM bookings WHERE property_id = ?', [$p['id']]);
    assert_true($b['total'] !== '1.00', 'override ignored');
    assert_eq(null, $b['override_reason']);
}

function test_owner_cancel_frees_dates_and_record_payment(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    ph_notify($b);
    act_as(owner_of($p), $p);
    http('POST', '/dashboard/bookings/' . $b['id'], ['do' => 'payment', 'amount' => reload_booking($b)['balance_due'], 'method' => 'cash']);
    assert_eq('paid', reload_booking($b)['payment_status']);
    http('POST', '/dashboard/bookings/' . $b['id'], ['do' => 'cancel', 'reason' => 'Guest asked by phone']);
    $b = reload_booking($b);
    assert_eq('cancelled', $b['status']);
    assert_eq('property', $b['cancelled_by']);
    assert_eq([], blocks_of($b));
}

function test_failed_email_is_queued_and_retried(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    $GLOBALS['__mail_fail'] = true;
    ph_notify($b);
    unset($GLOBALS['__mail_fail']);
    assert_eq('confirmed', reload_booking($b)['status'], 'mail failure does not undo the booking');
    $e = row("SELECT * FROM email_log WHERE template = 'guest_confirmation'");
    assert_eq('queued', $e['status']);
    assert_eq(1, (int)$e['attempts']);
    assert_true($e['error'] !== null);
    assert_eq(0, retry_email_queue(), 'not due yet');
    q('UPDATE email_log SET next_attempt_at = ?', [date('Y-m-d H:i:s', time() - 1)]);
    assert_eq(2, retry_email_queue());
    assert_eq('sent', val('SELECT status FROM email_log WHERE id = ?', [$e['id']]));
}

function test_bookings_screen_filters_csv_and_tenant_isolation(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    ph_notify($b);
    $other = make_property(['slug' => 'other', 'code' => 'OTH']);
    $ort = make_room_type($other, 'Other Room');
    $ou = make_unit($other, $ort, 'O1');
    $ob = make_booking($other, $ort, $ou, date('Y-m-d', strtotime('+5 days')), date('Y-m-d', strtotime('+6 days')));

    act_as(owner_of($p), $p);
    $res = http('GET', '/dashboard/bookings');
    assert_contains($b['reference'], $res['body']);
    assert_contains('Ana Perera', http('GET', '/dashboard/bookings?tab=all&q=ana')['body']);
    assert_not_contains($b['reference'], http('GET', '/dashboard/bookings?tab=all&q=nobody')['body']);
    $csv = http('GET', '/dashboard/bookings/export?tab=all');
    assert_contains('text/csv', $csv['headers']['Content-Type']);
    assert_contains($b['reference'], $csv['body']);
    assert_status(200, http('GET', '/dashboard/bookings/' . $b['id']));
    assert_status(404, http('GET', '/dashboard/bookings/' . $ob));
    http('POST', '/dashboard/bookings/' . $ob, ['do' => 'cancel', 'reason' => 'x']);
    assert_eq('confirmed', val('SELECT status FROM bookings WHERE id = ?', [$ob]));
    assert_status(404, http('GET', '/other/manage/' . $b['manage_token']), 'token only works on its own property');
}

function test_admin_bookings_and_conflicts_pages(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    ph_notify($b, '2', '1.00');
    act_as(make_user(['is_super_admin' => 1]));
    assert_contains('Pay Stay', http('GET', '/admin/bookings')['body']);
    assert_contains($b['reference'], http('GET', '/admin/payment-conflicts')['body']);
    act_as(owner_of($p), $p);
    assert_status(403, http('GET', '/admin/payment-conflicts'));
}
