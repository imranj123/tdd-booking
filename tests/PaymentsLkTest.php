<?php
declare(strict_types=1);

// payments.lk: hosted checkout over the API, signed webhook, declines, return page check, settings. No network: __http_fake.

const PLK_KEY = 'sk_test_AbC123def456';
const PLK_WH = 'whsec_TestSigningSecret789';

function plk_fixture(): array
{
    $p = make_property(['slug' => 'plk-stay', 'name' => 'PLK Stay', 'code' => 'PLK', 'email' => 'owner@plk.test', 'deposit_type' => 'percent', 'deposit_percent' => '50.00']);
    $rt = make_room_type($p, 'Garden Room');
    make_unit($p, $rt, 'Garden 1');
    make_gateway($p, 'payments_lk', [], ['secret_key' => PLK_KEY, 'webhook_secret' => PLK_WH]);
    return [$p, $rt];
}

function plk_payment(array $b, array $o = []): array
{
    return $o + ['object' => 'payment', 'id' => 'pay_x1n31wnp8nkbjkkhymtqd6zs', 'mode' => 'test', 'status' => 'succeeded', 'amountCents' => to_cents($b['deposit_due']),
        'currency' => 'LKR', 'reference' => $b['reference'], 'card' => ['scheme' => 'VISA', 'last4' => '4242']];
}

function plk_event(array $p, array $payment, string $type = 'payment.succeeded', array $o = []): array
{
    $raw = json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => $type, 'mode' => $o['mode'] ?? 'test', 'data' => $payment]);
    $t = $o['t'] ?? time();
    $sig = $o['sig'] ?? "t=$t,v1=" . PaymentsLkGateway::signature($raw, $t, $o['secret'] ?? PLK_WH);
    $GLOBALS['__raw_body'] = $raw . ($o['tamper'] ?? '');
    $_SESSION = [];
    $res = http('POST', '/payments/payments-lk/' . $p['id'] . '/notify', ['_token' => ''], 'booking.test', ['Payments-Signature' => $sig]);
    unset($GLOBALS['__raw_body']);
    return $res;
}

function test_plk_checkout_sends_server_amount_and_redirects(): void
{
    [$p, $rt] = plk_fixture();
    $b = pay_hold($p, $rt);
    $calls = [];
    $GLOBALS['__http_fake'] = function ($m, $url, $body, $headers) use (&$calls) {
        $calls[] = [$m, $url, json_decode((string)$body, true), $headers];
        return ['status' => 201, 'body' => json_encode(['id' => 'chk_abc', 'url' => 'https://payments.lk/checkout/chk_abc'])];
    };
    $res = http('GET', '/plk-stay/review/' . $b['manage_token']);
    assert_contains('payments.lk', $res['body']);
    assert_contains('now by card', $res['body']);
    $res = http('POST', '/plk-stay/review/' . $b['manage_token'], ['gateway' => 'payments_lk', 'amount' => '1']);
    assert_status(303, $res);
    assert_eq('https://payments.lk/checkout/chk_abc', $res['location']);
    assert_contains('https://payments.lk', security_headers()['Content-Security-Policy'], 'browser may follow the redirect');
    [$m, $url, $body, $headers] = $calls[0];
    assert_eq('POST https://api.payments.lk/v1/checkouts', "$m $url");
    assert_eq(to_cents($b['deposit_due']), $body['amountCents']);
    assert_eq('LKR', $body['currency']);
    assert_eq($b['reference'], $body['reference']);
    assert_eq('+94771234567', $body['customer']['phone']);
    assert_true(mb_strlen($body['description']) <= 120 && $body['expiresInMinutes'] >= 5 && $body['expiresInMinutes'] <= HOLD_MINUTES);
    assert_true(in_array('Authorization: Bearer ' . PLK_KEY, $headers, true));
    assert_true((bool)preg_grep('/^Idempotency-Key: [A-Za-z0-9_:.-]{8,255}$/', $headers));
    $b = reload_booking($b);
    assert_eq('pending', $b['status'], 'starting checkout never confirms');
    assert_eq('payments_lk', $b['payment_method']);
}

function test_plk_checkout_retries_without_guest_details_and_survives_refusal(): void
{
    [$p, $rt] = plk_fixture();
    $b = pay_hold($p, $rt);
    $bodies = [];
    $GLOBALS['__http_fake'] = function ($m, $u, $body) use (&$bodies) {
        $bodies[] = json_decode((string)$body, true);
        return isset(end($bodies)['customer']) ? ['status' => 400, 'body' => '{"code":"VALIDATION_FAILED"}'] : ['status' => 201, 'body' => '{"url":"https://payments.lk/checkout/chk_2"}'];
    };
    assert_status(303, http('POST', '/plk-stay/review/' . $b['manage_token'], ['gateway' => 'payments_lk']));
    assert_eq(2, count($bodies));

    $GLOBALS['__http_fake'] = fn() => ['status' => 409, 'body' => '{"code":"CONFLICT","reason":"monthly_limit_reached"}'];
    $res = http('POST', '/plk-stay/review/' . $b['manage_token'], ['gateway' => 'payments_lk']);
    assert_eq('/plk-stay/review/' . $b['manage_token'], $res['location']);
    assert_eq('pending', reload_booking($b)['status'], 'the hold is kept');
    $meta = (string)val("SELECT meta FROM activity_logs WHERE action = 'payment.checkout_failed'");
    assert_contains('monthly_limit_reached', $meta);
    assert_not_contains(PLK_KEY, $meta);

    $GLOBALS['__http_fake'] = fn() => ['status' => 201, 'body' => '{"url":"https://payments.lk.evil.test/checkout/x"}'];
    assert_eq('/plk-stay/review/' . $b['manage_token'], http('POST', '/plk-stay/review/' . $b['manage_token'], ['gateway' => 'payments_lk'])['location'], 'never redirects elsewhere');
}

function test_plk_signed_event_confirms_once(): void
{
    [$p, $rt] = plk_fixture();
    $b = pay_hold($p, $rt);
    assert_status(200, plk_event($p, plk_payment($b)));
    assert_status(200, plk_event($p, plk_payment($b)));
    $b2 = reload_booking($b);
    assert_eq('confirmed', $b2['status']);
    assert_eq($b['deposit_due'], $b2['amount_paid'], 'not counted twice');
    $pays = rows('SELECT * FROM payments WHERE booking_id = ?', [$b['id']]);
    assert_eq(1, count($pays));
    assert_eq(['payments_lk', 'success', 'VISA'], [$pays[0]['provider'], $pays[0]['status'], $pays[0]['method']]);
}

function test_plk_bad_signatures_are_rejected(): void
{
    [$p, $rt] = plk_fixture();
    $b = pay_hold($p, $rt);
    $pay = plk_payment($b);
    assert_status(400, plk_event($p, $pay, 'payment.succeeded', ['secret' => 'whsec_wrong']));
    assert_status(400, plk_event($p, $pay, 'payment.succeeded', ['tamper' => ' ']));
    assert_status(400, plk_event($p, $pay, 'payment.succeeded', ['t' => time() - 400]));
    assert_status(400, plk_event($p, $pay, 'payment.succeeded', ['sig' => '']));
    assert_eq('pending', reload_booking($b)['status']);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM payments'));
}

function test_plk_accepts_any_matching_signature_while_a_secret_is_rotated(): void
{
    [$p, $rt] = plk_fixture();
    $b = pay_hold($p, $rt);
    $raw = json_encode(['type' => 'payment.succeeded', 'mode' => 'test', 'data' => plk_payment($b)]);
    $t = time();
    $g = gateway_for($p, 'payments_lk');
    assert_true($g->verifyNotification(['raw' => $raw, 'signature' => "t=$t,v1=" . str_repeat('0', 64) . ',v1=' . PaymentsLkGateway::signature($raw, $t, PLK_WH)])['valid']);
}

function test_plk_other_property_mode_or_sale_never_confirms(): void
{
    [$p, $rt] = plk_fixture();
    $b = pay_hold($p, $rt);
    $other = make_property(['slug' => 'plk-other', 'code' => 'OTH']);
    make_gateway($other, 'payments_lk', [], ['secret_key' => 'sk_test_other', 'webhook_secret' => 'whsec_other']);
    assert_status(200, plk_event($other, plk_payment($b), 'payment.succeeded', ['secret' => 'whsec_other']), 'validly signed by another property');
    assert_status(200, plk_event($p, plk_payment($b), 'payment.succeeded', ['mode' => 'live']));
    assert_status(200, plk_event($p, plk_payment($b, ['reference' => 'shop-order-8'])), 'another sale on the account');
    assert_status(200, plk_event($p, ['id' => 'chk_1'], 'checkout.expired'));
    $none = make_property(['slug' => 'plk-none', 'code' => 'NON']);
    assert_status(404, plk_event($none, plk_payment($b)));
    assert_eq('pending', reload_booking($b)['status']);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM payments'));
}

function test_plk_decline_keeps_the_hold_and_a_retry_can_succeed(): void
{
    [$p, $rt] = plk_fixture();
    $b = pay_hold($p, $rt);
    assert_status(200, plk_event($p, plk_payment($b, ['status' => 'failed']), 'payment.failed'));
    assert_eq('pending', reload_booking($b)['status']);
    assert_eq(2, count(blocks_of($b)), 'rooms still held');
    assert_status(200, plk_event($p, plk_payment($b)));
    assert_eq('confirmed', reload_booking($b)['status']);
    assert_status(200, plk_event($p, plk_payment($b, ['status' => 'failed']), 'payment.failed'), 'late failure');
    assert_eq('success', val('SELECT status FROM payments WHERE booking_id = ?', [$b['id']]));
}

function test_plk_wrong_amount_becomes_conflict(): void
{
    [$p, $rt] = plk_fixture();
    $b = pay_hold($p, $rt);
    assert_status(200, plk_event($p, plk_payment($b, ['amountCents' => 200])));
    assert_eq('payment_conflict', reload_booking($b)['status']);
}

function test_plk_return_page_confirms_only_from_the_api(): void
{
    [$p, $rt] = plk_fixture();
    $b = pay_hold($p, $rt);
    q("UPDATE bookings SET payment_method = 'payments_lk' WHERE id = ?", [$b['id']]);
    $url = '/plk-stay/payment/' . $b['manage_token'] . '?checkout=chk_z6zf7gkx4fcwy3402kmwrm3w&status=succeeded';
    $answer = ['status' => 'requires_payment_method'];
    $GLOBALS['__http_fake'] = function () use (&$answer, $b) { return ['status' => 200, 'body' => json_encode(['mode' => 'test', 'payment' => plk_payment($b, $answer)])]; };
    $res = http('GET', $url);
    assert_contains('waiting for payments.lk', $res['body']);
    assert_eq('pending', reload_booking($b)['status'], 'status in the URL proves nothing');
    $answer = ['reference' => 'PLK-2612-ZZZZ'];
    http('GET', $url);
    assert_eq('pending', reload_booking($b)['status'], 'a payment for something else');
    $GLOBALS['__http_fake'] = function () { throw new RuntimeException('down'); };
    assert_status(200, http('GET', $url), 'API down');
    $answer = [];
    $GLOBALS['__http_fake'] = fn() => ['status' => 200, 'body' => json_encode(['mode' => 'test', 'payment' => plk_payment($b)])];
    http('GET', $url);
    assert_eq('confirmed', reload_booking($b)['status']);
    assert_status(200, plk_event($p, plk_payment($b)), 'webhook afterwards');
    assert_eq($b['deposit_due'], reload_booking($b)['amount_paid']);
}

function test_plk_settings_encrypt_keys_check_mode_and_show_webhook(): void
{
    [$p] = owner_session();
    $secrets = ['secret_key' => PLK_KEY, 'webhook_secret' => PLK_WH];
    $res = http('POST', '/dashboard/settings/payments', ['gateway' => 'payments_lk', 'secret' => $secrets, 'mode' => 'live', 'is_enabled' => '1']);
    assert_status(200, $res);
    assert_contains('This key is for the other mode', $res['body']);
    assert_eq(null, gateway_row($p, 'payments_lk'));
    assert_status(200, save_gateway('payments_lk', [], ['secret_key' => PLK_KEY]), 'signing secret is required');
    assert_status(302, save_gateway('payments_lk', [], $secrets));
    assert_not_contains(PLK_KEY, (string)gateway_row($p, 'payments_lk')['secrets']);
    $page = http('GET', '/dashboard/settings/payments')['body'];
    assert_contains('https://booking.test/payments/payments-lk/' . $p['id'] . '/notify', $page);
    assert_not_contains(PLK_KEY, $page);
    assert_not_contains(PLK_WH, $page);
}
