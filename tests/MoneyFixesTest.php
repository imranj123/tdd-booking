<?php
declare(strict_types=1);

// Phase 0: statement currency, voids, late and changed bookings, interrupted payments, refunds, chargebacks,
// approval deadlines, hold limits, email claiming. Uses the fixtures of ReportsTest, PaymentsTest and PaymentsLkTest.

function p0_day(int $n): string { return add_days(date('Y-m-d'), $n); }
function p0_stay(array $p, int $rt): array { return rep_book($p, $rt, p0_day(10), p0_day(11)); }
function p0_past(int $minutes = 1): string { return date('Y-m-d H:i:s', time() - $minutes * 60); }
function p0_lines(array $st, string $kind): array { return array_values(array_filter(statement_lines($st), fn($l) => $l['kind'] === $kind)); }
function p0_rates(): void
{
    foreach (['USD' => '1', 'LKR' => '300'] as $c => $r) q("INSERT INTO exchange_rates (base, quote, rate, fetched_at) VALUES ('USD', ?, ?, NOW()) ON DUPLICATE KEY UPDATE rate = VALUES(rate)", [$c, $r]);
    unset($GLOBALS['__fx_rates']);
}
function p0_usd(array $p): array
{
    q("UPDATE properties SET currency = 'USD' WHERE id = ?", [$p['id']]);
    return row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
}

/* ---------- Statements ---------- */

function test_usd_property_is_billed_in_usd(): void
{
    [$p, $rt] = bill_fixture();
    $p = p0_usd($p);
    $b = p0_stay($p, $rt);
    assert_eq('USD', $b['currency']);
    $st = generate_statement($p, bill_month());
    assert_eq(['USD', '1000.00', '1000.00'], [$st['currency'], $st['commission_amount'], $st['total_due']]);
    $st = issue_statement($st);
    act_as(owner_of($p), $p);
    assert_contains(money('1000.00', 'USD'), http('GET', '/dashboard/billing/' . $st['id'])['body']);
}

function test_booking_in_another_currency_is_converted_at_a_saved_rate(): void
{
    [$p, $rt] = bill_fixture();
    $b = p0_stay($p, $rt);
    q("UPDATE bookings SET currency = 'USD' WHERE id = ?", [$b['id']]);       // taken before the property moved to LKR
    assert_throws(fn() => generate_statement($p, bill_month()), 'no rate: nothing is billed');
    assert_eq(0, (int)val('SELECT COUNT(*) FROM statements'), 'and nothing half-made is left');
    p0_rates();
    $st = generate_statement($p, bill_month());
    $l = statement_lines($st)[0];
    assert_eq(['LKR', '3000000.00', '10000.00', '300000.00'], [$st['currency'], $l['base'], $l['src_base'], $l['amount']]);
    assert_eq('300.00000000', $l['fx_rate']);
    $st = issue_statement($st);
    // The rate moves: the billed booking must not create a difference, and a cancellation credits exactly what was billed.
    q("UPDATE exchange_rates SET rate = 330 WHERE quote = 'LKR'");
    unset($GLOBALS['__fx_rates']);
    assert_eq('0.00', generate_statement($p, bill_next())['total_due']);
    cancel_booking($b, 'guest', 'x');
    assert_eq('-300000.00', generate_statement($p, bill_next())['total_due']);
}

function test_monthly_fee_in_lkr_is_converted_for_a_usd_property(): void
{
    [$p] = bill_fixture('excl_tax', 'hybrid', '30000.00');
    $p = p0_usd($p);
    p0_rates();
    $st = generate_statement($p, bill_month());
    assert_eq(['USD', '100.00', '100.00'], [$st['currency'], $st['monthly_fee'], $st['total_due']]);
}

function test_one_failing_property_does_not_stop_the_monthly_run(): void
{
    [$p] = bill_fixture('excl_tax', 'hybrid', '30000.00');
    p0_usd($p);                                                                 // no rate known → fails
    $ok = make_property(['slug' => 'fine-stay', 'code' => 'FIN', 'plan_id' => $p['plan_id']]);
    assert_eq(1, generate_all_statements(bill_month()));
    assert_eq((string)$ok['id'], (string)val('SELECT property_id FROM statements'));
    assert_eq(1, (int)val("SELECT COUNT(*) FROM activity_logs WHERE action = 'statement.failed'"));
}

function test_voided_statement_can_be_replaced_and_bills_once(): void
{
    [$p, $rt] = bill_fixture();
    p0_stay($p, $rt);
    act_as(make_user(['is_super_admin' => 1]));
    $old = issue_statement(generate_statement($p, bill_month()));
    http('POST', '/admin/billing/' . $old['id'], ['do' => 'void', 'reason' => 'Wrong discount']);
    assert_eq('void', generate_statement($p, bill_month())['status'], 'the nightly job never undoes a void');
    assert_eq(0, count(statement_lines(generate_statement($p, bill_next()))), 'the next month leaves them alone');
    assert_contains('Create a new statement', http('GET', '/admin/billing/' . $old['id'])['body']);

    $res = http('POST', '/admin/billing/' . $old['id'], ['do' => 'replace']);
    $new = row("SELECT * FROM statements WHERE property_id = ? AND period_month = ? AND status = 'draft'", [$p['id'], bill_month()]);
    assert_eq('/admin/billing/' . $new['id'], $res['location']);
    assert_eq('1000.00', $new['total_due']);
    http('POST', '/admin/billing/' . $old['id'], ['do' => 'replace']);
    assert_eq(2, (int)val('SELECT COUNT(*) FROM statements WHERE period_month = ?', [bill_month()]), 'asking twice makes one');
    assert_contains('Replaced by', http('GET', '/admin/billing/' . $old['id'])['body']);
    $new = issue_statement($new);
    assert_true($new['number'] !== $old['number']);
    void_statement($new, 'again');                                              // a second void of the same month is fine too
    assert_eq('1000.00', generate_statement($p, bill_month(), true)['total_due']);
    assert_status(200, http('GET', '/admin/billing'));
}

function test_booking_confirmed_after_its_statement_was_issued_is_billed_next_month(): void
{
    [$p, $rt] = bill_fixture();
    issue_statement(generate_statement($p, bill_month()));
    $b = p0_stay($p, $rt);
    $next = generate_statement($p, bill_next());
    $l = p0_lines($next, 'booking');
    assert_eq([1, $b['reference'], '1000.00'], [count($l), $l[0]['reference'], $l[0]['amount']]);
    assert_contains('Late:', $l[0]['description']);
    generate_statement($p, bill_next());
    issue_statement($next);
    assert_eq('0.00', generate_statement($p, date('Y-m', strtotime(bill_next() . '-01 +1 month')))['total_due'], 'billed once');
}

function test_late_booking_is_judged_by_the_plan_of_its_own_month(): void
{
    [$p, $rt, $plan] = bill_fixture();
    q("UPDATE plans SET commission_sources = 'website' WHERE id = ?", [$plan]);
    issue_statement(generate_statement($p, bill_month()));
    p0_stay($p, $rt);                                                            // entered by hand: free that month
    q("UPDATE plans SET commission_sources = 'website,manual' WHERE id = ?", [$plan]);
    assert_eq('0.00', generate_statement($p, bill_next())['total_due']);
}

function test_price_change_after_billing_becomes_a_correction_once(): void
{
    [$p, $rt] = bill_fixture();
    $b = p0_stay($p, $rt);
    issue_statement(generate_statement($p, bill_month()));
    booking_addon_add($b, ['addon_id' => null, 'name' => 'Dinner', 'pricing_type' => 'per_booking', 'unit_price' => '2000.00', 'quantity' => 1, 'total' => '2000.00', 'taxable' => 1, 'info' => []]);
    $next = generate_statement($p, bill_next());
    $c = p0_lines($next, 'correction');
    assert_eq([1, '2000.00', '200.00'], [count($c), $c[0]['base'], $c[0]['amount']]);
    assert_eq('200.00', $next['adjustments']);
    $next = issue_statement($next);
    assert_true(str_starts_with(statement_pdf($next, $p), '%PDF'));
    act_as(owner_of($p), $p);
    assert_contains('Changed after billing', http('GET', '/dashboard/billing/' . $next['id'])['body']);
    $third = date('Y-m', strtotime(bill_next() . '-01 +1 month'));
    assert_eq('0.00', generate_statement($p, $third)['total_due'], 'only once');
    cancel_booking(reload_booking($b), 'property', 'x');
    assert_eq('-1200.00', generate_statement($p, $third)['total_due'], 'a later cancellation credits everything billed');
}

function test_no_show_pays_commission_only_on_what_was_kept(): void
{
    [$p, $rt] = bill_fixture();
    $b = p0_stay($p, $rt);
    record_payment($b, '5900.00', 'cash', null, null);                           // half of 11,800
    release_booking(reload_booking($b), 'no_show');
    assert_eq('500.00', generate_statement($p, bill_month())['total_due']);
    q("UPDATE bookings SET amount_paid = 0 WHERE id = ?", [$b['id']]);
    assert_eq('0.00', generate_statement($p, bill_month())['total_due']);
}

function test_ota_never_pays_commission_even_on_an_old_plan(): void
{
    [$p, $rt, $plan] = bill_fixture();
    q("UPDATE plans SET commission_sources = 'website,manual,ota' WHERE id = ?", [$plan]);
    $b = p0_stay($p, $rt);
    q("UPDATE bookings SET source = 'ota' WHERE id = ?", [$b['id']]);
    assert_eq('0.00', generate_statement($p, bill_month())['total_due']);
    act_as(make_user(['is_super_admin' => 1]));
    assert_not_contains('including OTA', http('GET', '/admin/plans/new')['body']);
    http('POST', '/admin/plans/new', ['name' => 'Sneaky', 'billing_type' => 'commission', 'commission_percent' => '5', 'commission_base' => 'excl_tax', 'commission_sources' => 'website,manual,ota', 'is_active' => '1']);
    assert_eq(0, (int)val("SELECT COUNT(*) FROM plans WHERE name = 'Sneaky'"));
}

function test_admin_booking_totals_match_the_statement(): void
{
    [$p, $rt] = bill_fixture();
    p0_stay($p, $rt);
    $ota = rep_book($p, $rt, p0_day(20), p0_day(21));
    q("UPDATE bookings SET source = 'ota' WHERE id = ?", [$ota['id']]);
    act_as(make_user(['is_super_admin' => 1]));
    $body = http('GET', '/admin/bookings')['body'];
    assert_contains(money('23600.00', 'LKR'), $body);
    assert_contains('<td class="num">' . money('1000.00', 'LKR') . '</td>', $body, 'without tax, without OTA');
}

/* ---------- Interrupted payments ---------- */

function p0_crash(callable $f): void
{
    $GLOBALS['__before_payment_confirm'] = function () { throw new RuntimeException('server stopped'); };
    try { $f(); fail_test('should have stopped'); } catch (RuntimeException $e) { if ($e->getMessage() !== 'server stopped') throw $e; }
    finally { unset($GLOBALS['__before_payment_confirm']); }
}

function test_interrupted_payhere_payment_is_finished_by_the_next_notification(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    p0_crash(fn() => ph_notify($b));
    assert_eq('pending', reload_booking($b)['status']);
    assert_eq([['status' => 'pending', 'applied' => 0]], array_map(fn($x) => ['status' => $x['status'], 'applied' => (int)$x['applied']], rows('SELECT status, applied FROM payments')));
    act_as(make_user(['is_super_admin' => 1]));
    assert_contains('Paid but not confirmed', http('GET', '/admin/payment-conflicts')['body']);
    assert_status(200, ph_notify($b));
    assert_eq(['confirmed', $b['deposit_due']], [reload_booking($b)['status'], reload_booking($b)['amount_paid']]);
    assert_eq(['success', 1], [val('SELECT status FROM payments'), (int)val('SELECT applied FROM payments')]);
}

function test_interrupted_payment_is_recovered_by_the_job_once(): void
{
    [$p, $rt] = plk_fixture();
    $b = pay_hold($p, $rt);
    p0_crash(fn() => plk_event($p, plk_payment($b)));
    assert_eq(0, recover_unapplied_payments(), 'a payment still being handled is left alone');
    q('UPDATE payments SET updated_at = ?', [p0_past(5)]);
    assert_contains('payments recovered: 1', run_frequent_jobs());
    assert_eq(['confirmed', $b['deposit_due']], [reload_booking($b)['status'], reload_booking($b)['amount_paid']]);
    assert_eq(0, recover_unapplied_payments());
    assert_status(200, plk_event($p, plk_payment($b)));
    assert_eq($b['deposit_due'], reload_booking($b)['amount_paid'], 'not counted twice');
    assert_eq(1, (int)val("SELECT COUNT(*) FROM email_log WHERE template = 'guest_confirmation'"));
}

function test_recovered_payment_for_taken_rooms_becomes_a_conflict(): void
{
    [$p, $rt, $u] = pay_fixture();
    $b = pay_hold($p, $rt);
    p0_crash(fn() => ph_notify($b));
    q('UPDATE payments SET updated_at = ?', [p0_past(5)]);
    release_booking(reload_booking($b), 'expired');
    make_booking($p, $rt, $u, $b['check_in'], $b['check_out']);
    assert_eq(1, recover_unapplied_payments());
    assert_eq(['payment_conflict', $b['deposit_due']], [reload_booking($b)['status'], reload_booking($b)['amount_paid']]);
    assert_eq('success', val('SELECT status FROM payments'));
}

/* ---------- Refunds and chargebacks ---------- */

function test_refunds_reduce_paid_amount_and_have_limits(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);                                                      // total 20,000, deposit 10,000
    ph_notify($b);
    act_as(owner_of($p), $p);
    $url = '/dashboard/bookings/' . $b['id'];
    $pay = (int)val('SELECT id FROM payments');
    assert_contains('Record a refund', http('GET', $url)['body']);
    http('POST', $url, ['do' => 'refund', 'payment_id' => (string)$pay, 'amount' => '10000.01']);
    http('POST', $url, ['do' => 'refund', 'payment_id' => (string)$pay, 'amount' => '-5']);
    http('POST', $url, ['do' => 'refund', 'payment_id' => (string)$pay, 'amount' => '0']);
    assert_eq('10000.00', reload_booking($b)['amount_paid'], 'bad amounts are refused');
    http('POST', $url, ['do' => 'refund', 'payment_id' => (string)$pay, 'amount' => '4000', 'note' => 'Goodwill']);
    assert_eq(['6000.00', 'deposit_paid'], [reload_booking($b)['amount_paid'], reload_booking($b)['payment_status']]);
    http('POST', $url, ['do' => 'refund', 'payment_id' => (string)$pay, 'amount' => '6000.01']);
    assert_eq('6000.00', reload_booking($b)['amount_paid'], 'never more than is left');
    http('POST', $url, ['do' => 'refund', 'payment_id' => (string)$pay, 'amount' => '6000']);
    $b = reload_booking($b);
    assert_eq(['0.00', 'refunded', 'confirmed'], [$b['amount_paid'], $b['payment_status'], $b['status']]);
    assert_not_contains('Record a refund', http('GET', $url)['body']);
    assert_eq(2, (int)val("SELECT COUNT(*) FROM activity_logs WHERE action = 'payment.refund_recorded'"));
    $r = report_section(report_data($p, p0_day(-1), p0_day(1)), 'payments')[1];
    assert_eq(0, array_sum(array_map(fn($x) => to_cents($x[3]), $r)), 'the report nets to zero');
}

function test_refund_permissions_and_tenant_isolation(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    ph_notify($b);
    $pay = (int)val('SELECT id FROM payments');
    $post = ['do' => 'refund', 'payment_id' => (string)$pay, 'amount' => '100'];
    $front = make_user();
    add_member($p, $front, 'front_desk');
    act_as($front, $p);
    assert_status(403, http('POST', '/dashboard/bookings/' . $b['id'], $post));
    assert_not_contains('Record a refund', http('GET', '/dashboard/bookings/' . $b['id'])['body']);
    $o = make_property(['slug' => 'ref-other', 'code' => 'ROT']);
    $ort = make_room_type($o, 'X');
    $ob = make_booking($o, $ort, make_unit($o, $ort), p0_day(5), p0_day(6));
    act_as(owner_of($o), $o);
    assert_status(404, http('POST', '/dashboard/bookings/' . $b['id'], $post));
    http('POST', '/dashboard/bookings/' . $ob, $post);                           // own booking, someone else's payment
    assert_eq(0, (int)val("SELECT COUNT(*) FROM payments WHERE status = 'refunded'"));
    assert_eq('10000.00', reload_booking($b)['amount_paid']);
    act_as(owner_of($p), $p);
    http('POST', '/dashboard/bookings/' . $b['id'], $post);                      // the same form works for the owner
    assert_eq('9900.00', reload_booking($b)['amount_paid']);
}

function test_refund_of_a_wrong_amount_does_not_change_paid(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    ph_notify($b, '2', '500.00');
    [$b2, $err] = record_refund(reload_booking($b), (int)val('SELECT id FROM payments'), '500.00', '', null);
    assert_eq([null, '0.00', 'payment_conflict'], [$err, $b2['amount_paid'], $b2['status']]);
}

function test_refund_reduces_commission_before_and_after_billing(): void
{
    [$p, $rt] = bill_fixture();
    $b = p0_stay($p, $rt);
    $b = record_payment($b, '11800.00', 'cash', null, null);
    $pay = (int)val('SELECT id FROM payments');
    record_refund($b, $pay, '2360.00', 'Late pool repair', null);                // 20%
    $st = generate_statement($p, bill_month());
    assert_eq('800.00', $st['total_due']);
    issue_statement($st);
    record_refund(reload_booking($b), $pay, '2360.00', '', null);
    assert_eq('-200.00', generate_statement($p, bill_next())['total_due']);
    record_payment(reload_booking($b), '4720.00', 'cash', 'Paid again', null);   // paid in full after all
    assert_eq('200.00', generate_statement($p, bill_next())['total_due']);
}

function test_chargeback_takes_the_money_off_once(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    ph_notify($b);
    record_refund(reload_booking($b), (int)val('SELECT id FROM payments'), '1000.00', '', null);
    $GLOBALS['__mail'] = [];
    assert_status(200, ph_notify($b, '-3'));
    $c = reload_booking($b);
    assert_eq(['0.00', 'unpaid', 'confirmed'], [$c['amount_paid'], $c['payment_status'], $c['status']]);
    assert_eq('chargedback', val("SELECT status FROM payments WHERE provider_payment_id IS NOT NULL"));
    $mails = count($GLOBALS['__mail']);
    assert_true($mails > 0, 'the property is told');
    ph_notify($b, '-3');
    assert_eq($mails, count($GLOBALS['__mail']), 'a repeat changes nothing');
}

/* ---------- Approval deadline and hold limits ---------- */

function p0_request(): array
{
    [$p, $rt] = pay_fixture();
    make_gateway($p, 'pay_at_property');
    $b = pay_hold($p, $rt);
    choose_manual_payment($b, 'pay_at_property');
    return [$p, $rt, reload_booking($b)];
}

function test_unanswered_request_is_reminded_then_expires(): void
{
    [$p, , $b] = p0_request();
    $left = strtotime($b['approval_expires_at']) - time();
    assert_true($left > 86000 && $left <= 86400, '24 hours by default');
    act_as(owner_of($p), $p);
    assert_contains('Approve or decline before', http('GET', '/dashboard/bookings/' . $b['id'])['body']);
    assert_eq(['expired' => 0, 'reminded' => 0], expire_approvals());
    q('UPDATE bookings SET approval_remind_at = ? WHERE id = ?', [p0_past(), $b['id']]);
    assert_eq(['expired' => 0, 'reminded' => 1], expire_approvals());
    assert_eq(['expired' => 0, 'reminded' => 0], expire_approvals(), 'one reminder only');
    q('UPDATE bookings SET approval_expires_at = ? WHERE id = ?', [p0_past(), $b['id']]);
    $GLOBALS['__mail'] = [];
    assert_eq(['expired' => 1, 'reminded' => 0], expire_approvals());
    assert_eq('expired', reload_booking($b)['status']);
    assert_eq([], blocks_of($b));
    $to = array_column($GLOBALS['__mail'], 'to');
    sort($to);
    assert_eq(['ana@example.com', 'owner@paystay.test'], $to);
    assert_eq(['expired' => 0, 'reminded' => 0], expire_approvals());
}

function test_approved_or_paid_requests_do_not_expire(): void
{
    [$p, $rt, $b] = p0_request();
    confirm_booking($b, ['method' => 'pay_at_property']);
    assert_eq([null, null], [reload_booking($b)['approval_expires_at'], reload_booking($b)['approval_remind_at']]);
    $c = pay_hold($p, $rt, 30);
    choose_manual_payment($c, 'pay_at_property');
    record_payment($c, '100.00', 'bank_transfer', null, null);
    q('UPDATE bookings SET approval_expires_at = ? WHERE id = ?', [p0_past(), $c['id']]);
    assert_eq(0, expire_approvals()['expired']);
    assert_eq('pending', reload_booking($c)['status']);
}

function test_approval_hours_setting(): void
{
    [$p] = pay_fixture(['approval_hours' => 48]);
    make_gateway($p, 'pay_at_property');
    $b = pay_hold($p, (int)val('SELECT id FROM room_types'));
    choose_manual_payment($b, 'pay_at_property');
    assert_true(strtotime(reload_booking($b)['approval_expires_at']) - time() > 47 * 3600);
    act_as(owner_of($p), $p);
    assert_contains('Hours you have to approve a request', http('GET', '/dashboard/settings/policies')['body']);
}

function p0_web_hold(array $p, int $rt, string $email, string $ip, int $from): array
{
    [$s] = validate_search($p, ['check_in' => p0_day($from), 'check_out' => p0_day($from + 1), 'adults' => '2', 'children' => '0']);
    return create_hold($p, $s, [$rt => 1], ['name' => 'G', 'email' => $email, 'phone' => '+94 770000000', 'country' => 'Sri Lanka'], 'website', ['visitor' => $ip]);
}

function test_guest_cannot_hold_the_whole_calendar(): void
{
    [$p, $rt] = pay_fixture();
    for ($i = 0; $i < MAX_HOLDS_PER_EMAIL; $i++) $last = p0_web_hold($p, $rt, 'a@x.test', "198.51.100.$i", 10 + $i);
    assert_throws(fn() => p0_web_hold($p, $rt, 'a@x.test', '198.51.100.99', 30), 'same email, new address');
    assert_eq([], blocks_of(['property_id' => $p['id'], 'id' => 0]));
    p0_web_hold($p, $rt, 'b@x.test', '198.51.100.99', 30);                       // another guest is not affected
    release_booking($last, 'expired');
    p0_web_hold($p, $rt, 'a@x.test', '198.51.100.99', 31);                       // room again after one ends
    assert_false(str_contains((string)val('SELECT hold_ip FROM bookings ORDER BY id DESC LIMIT 1'), '198.51'), 'no address stored');
}

function test_one_address_has_a_hold_limit_but_staff_do_not(): void
{
    [$p, $rt] = pay_fixture();
    for ($i = 0; $i < MAX_HOLDS_PER_IP; $i++) p0_web_hold($p, $rt, "g$i@x.test", '198.51.100.7', 10 + $i);
    assert_throws(fn() => p0_web_hold($p, $rt, 'new@x.test', '198.51.100.7', 40));
    p0_web_hold($p, $rt, 'new@x.test', '198.51.100.8', 40);
    rep_book($p, $rt, p0_day(50), p0_day(51));
    q('UPDATE bookings SET created_at = ?', [p0_past(8 * 24 * 60)]);
    run_daily_jobs();
    assert_eq(0, (int)val('SELECT COUNT(*) FROM bookings WHERE hold_ip IS NOT NULL'), 'cleared after a week');
}

function test_website_checkout_applies_the_hold_limit(): void
{
    [$p, $rt] = pay_fixture();
    for ($i = 0; $i < MAX_HOLDS_PER_EMAIL; $i++) p0_web_hold($p, $rt, 'ana@example.com', '', 10 + $i);
    $res = http('POST', '/pay-stay/details?check_in=' . p0_day(40) . '&check_out=' . p0_day(41) . "&adults=2&children=0&qty[$rt]=1",
        ['name' => 'Ana Perera', 'email' => 'Ana@Example.com', 'dial' => '94', 'phone' => '771234567', 'country' => 'Sri Lanka', 'accept' => '1']);
    assert_status(302, $res);
    assert_eq(MAX_HOLDS_PER_EMAIL, (int)val('SELECT COUNT(*) FROM bookings'));
}

/* ---------- Emails ---------- */

function test_claimed_email_is_not_sent_twice(): void
{
    [$p, $rt] = pay_fixture();
    $GLOBALS['__mail_fail'] = true;
    $b = pay_hold($p, $rt);
    ph_notify($b);
    unset($GLOBALS['__mail_fail']);
    $id = (int)val('SELECT id FROM email_log ORDER BY id LIMIT 1');
    $GLOBALS['__mail'] = [];
    q('UPDATE email_log SET next_attempt_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() + 600), $id]);   // claimed by another run
    assert_false(send_queued_email($id));
    assert_eq(0, count($GLOBALS['__mail']));
    q('UPDATE email_log SET next_attempt_at = ? WHERE id = ?', [p0_past(), $id]);                          // that run died: due again
    assert_true(send_queued_email($id));
    assert_true(send_queued_email($id), 'already sent');
    assert_eq(1, count($GLOBALS['__mail']));
}
