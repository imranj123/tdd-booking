<?php
declare(strict_types=1);

// Phase 2: payment checks, disputes, part payments, reminders, setup guide, demo property, brand.
// Uses the fixtures of ReportsTest (bill_fixture), PaymentsTest (pay_fixture) and MoneyFixesTest (p0_stay, p0_lines).

function p2_on(string $feature): void { save_feature($feature, 'on', []); }
function p2_open(array $p): array { reconcile_property((int)$p['id']); return rows("SELECT * FROM reconciliation_items WHERE property_id = ? AND status = 'open' ORDER BY id", [$p['id']]); }
function p2_kinds(array $p): array { return array_column(p2_open($p), 'kind'); }
function p2_refresh(array $p): array { return row('SELECT * FROM properties WHERE id = ?', [$p['id']]); }

// An issued statement with one booking: commission 1,000.00. Returns [property, statement, line, booking].
function p2_issued(): array
{
    [$p, $rt] = bill_fixture();
    $b = p0_stay($p, $rt);
    $st = issue_statement(generate_statement($p, bill_month()));
    return [$p, $st, statement_lines($st)[0], $b];
}

function p2_dispute(array $p, array $st, array $line): array
{
    [$d, $err] = open_dispute($st, $line, 'amount', 'This price is not right', (int)owner_of($p)['id']);
    if ($err) fail_test($err);
    return $d;
}

/* ---------- Payment checks ---------- */

function test_payment_check_finds_a_wrong_paid_amount_and_closes_by_itself(): void
{
    [$p, $rt] = rep_fixture();
    $b = record_payment(p0_stay($p, $rt), '4000.00', 'cash', null, null);
    [$b] = record_refund($b, (int)val('SELECT MAX(id) FROM payments'), '1000.00', 'part back', null);
    assert_eq([], p2_kinds($p), 'payments less refunds match');
    q('UPDATE bookings SET amount_paid = 9000 WHERE id = ?', [$b['id']]);
    $open = p2_open($p);
    assert_eq(['amount'], array_column($open, 'kind'));
    assert_eq('6000.00', $open[0]['amount']);
    p2_open($p);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM reconciliation_items'), 'checking again adds nothing');
    q('UPDATE bookings SET amount_paid = 3000 WHERE id = ?', [$b['id']]);
    assert_eq([], p2_kinds($p));
    q("UPDATE bookings SET amount_paid = 9000, source = 'ota' WHERE id = ?", [$b['id']]);
    assert_eq([], p2_kinds($p), 'OTA bookings are paid elsewhere');
}

function test_payment_check_closed_by_a_person_stays_closed_until_the_amount_changes(): void
{
    [$p, $rt] = rep_fixture();
    $b = record_payment(p0_stay($p, $rt), '4000.00', 'cash', null, null);
    cancel_booking($b, 'property', 'x');
    $open = p2_open($p);
    assert_eq(['cancelled_paid'], array_column($open, 'kind'));
    $u = owner_of($p);
    assert_true(resolve_recon_item((int)$p['id'], (int)$open[0]['id'], ' ', (int)$u['id']) !== null, 'a note is needed');
    assert_eq(null, resolve_recon_item((int)$p['id'], (int)$open[0]['id'], 'Kept as the late fee', (int)$u['id']));
    assert_eq([], p2_kinds($p));
    record_refund(reload_booking($b), (int)val('SELECT MAX(id) FROM payments'), '1000.00', '', null);
    assert_eq(['cancelled_paid'], p2_kinds($p), 'a different amount is a new question');
}

function test_payment_check_lists_gateway_problems(): void
{
    [$p, $rt] = pay_fixture();
    $b = pay_hold($p, $rt);
    $pay = fn(string $status, string $id, int $applied = 1) => insert('payments', ['property_id' => $p['id'], 'booking_id' => $b['id'], 'provider' => 'payhere', 'provider_payment_id' => $id, 'amount' => '500.00', 'currency' => 'LKR',
        'status' => $status, 'applied' => $applied, 'created_at' => now(), 'updated_at' => p0_past(30)]);
    $wrong = $pay('rejected', 'P1');
    $pay('chargedback', 'P2');
    $pay('pending', 'P3', 0);
    $pay('failed', 'P4');
    $kinds = p2_kinds($p);
    sort($kinds);
    assert_eq(['chargeback', 'rejected', 'unconfirmed'], $kinds);
    record_refund($b, $wrong, '500.00', 'sent back', null);
    assert_false(in_array('rejected', p2_kinds($p), true), 'refunded in full');
}

function test_payment_checks_page_access_and_property_separation(): void
{
    [$p, $rt] = rep_fixture();
    $b = record_payment(p0_stay($p, $rt), '4000.00', 'cash', null, null);
    cancel_booking($b, 'property', 'x');
    $item = p2_open($p)[0];
    $o = owner_of($p);
    act_as($o, $p);
    assert_status(404, http('GET', '/dashboard/payment-checks'), 'feature off');
    p2_on('payment_checks');
    assert_contains($b['reference'], http('GET', '/dashboard/payment-checks')['body']);
    $front = make_user();
    add_member($p, $front, 'front_desk');
    act_as($front, $p);
    assert_status(403, http('GET', '/dashboard/payment-checks'));

    $other = make_property();
    act_as(owner_of($other), $other);
    assert_not_contains($b['reference'], http('GET', '/dashboard/payment-checks')['body']);
    http('POST', '/dashboard/payment-checks', ['do' => 'resolve', 'id' => (string)$item['id'], 'note' => 'not mine']);
    assert_eq('open', val('SELECT status FROM reconciliation_items WHERE id = ?', [$item['id']]));
    assert_status(403, http('GET', '/admin/payment-checks'));
    act_as($o, $p);
    http('POST', '/dashboard/payment-checks', ['do' => 'resolve', 'id' => (string)$item['id'], 'note' => 'Late fee kept']);
    assert_eq('resolved', val('SELECT status FROM reconciliation_items WHERE id = ?', [$item['id']]));
    assert_status(200, http('GET', '/dashboard/payment-checks'));
    q("UPDATE reconciliation_items SET status = 'open'");
    act_as(op_admin());
    assert_contains('Rep Stay', http('GET', '/admin/payment-checks')['body']);
}

/* ---------- Part payments and reminders ---------- */

function test_part_payments_close_a_statement_only_when_it_is_fully_paid(): void
{
    [$p, $st] = p2_issued();
    act_as(op_admin());
    $url = '/admin/billing/' . $st['id'];
    $pay = fn(string $amount, string $ref = 'BOC-1', ?string $day = null) => http('POST', $url, ['do' => 'payment', 'amount' => $amount, 'reference' => $ref, 'paid_on' => $day ?? date('Y-m-d')]);
    $status = fn() => val('SELECT status FROM statements WHERE id = ?', [$st['id']]);
    $pay('400.00');
    assert_eq('issued', $status());
    foreach ([['600.01'], ['0'], ['-5'], ['100', ''], ['100', 'X', add_days(date('Y-m-d'), 2)]] as $bad) $pay(...$bad);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM statement_payments'), 'too much, nothing, no reference and future dates are refused');
    assert_contains('600.00', http('GET', $url)['body']);
    assert_contains('600.00', http('GET', '/admin/billing')['body'], 'only the unpaid part is due');
    assert_throws(fn() => void_statement(row('SELECT * FROM statements WHERE id = ?', [$st['id']]), 'x'), 'money was received');
    act_as(owner_of($p), $p);
    assert_contains('Received so far', http('GET', '/dashboard/billing/' . $st['id'])['body']);
    act_as(op_admin_again());
    $pay('600.00', 'BOC-2');
    assert_eq('paid', $status());
    assert_eq('BOC-2', val('SELECT payment_reference FROM statements WHERE id = ?', [$st['id']]));
    $pay('1.00');
    assert_eq(2, (int)val('SELECT COUNT(*) FROM statement_payments'), 'a paid statement takes no more');
}
function op_admin_again(): array { return row("SELECT * FROM users WHERE email = 'boss@tdd.test'"); }

function test_overdue_reminders_are_sent_once_per_step_and_only_with_the_feature(): void
{
    [$p, $st] = p2_issued();
    owner_of($p);
    $late = fn(int $days) => q('UPDATE statements SET due_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - $days * 86400 - 60), $st['id']]);
    $late(2);
    assert_eq(0, send_statement_reminders(), 'feature off');
    p2_on('statement_reminders');
    $GLOBALS['__mail'] = [];
    assert_eq(1, send_statement_reminders());
    assert_eq(0, send_statement_reminders(), 'not twice');
    assert_eq(1, count($GLOBALS['__mail']));
    assert_contains('1,000.00', $GLOBALS['__mail'][0]['html']);
    $late(40);
    assert_eq(1, send_statement_reminders(), 'one email, not one per missed step');
    assert_eq(0, send_statement_reminders());
    q('UPDATE statements SET reminders_sent = 0');
    p2_dispute($p, $st, statement_lines($st)[0]);
    assert_eq(0, send_statement_reminders(), 'everything is being disputed');
    assert_eq([], property_overdue_statements((int)$p['id']));
}

/* ---------- Disputes ---------- */

function test_dispute_from_owner_to_credit_on_the_next_statement(): void
{
    [$p, $st, $line, $b] = p2_issued();
    $o = owner_of($p);
    $url = "/dashboard/billing/{$st['id']}/lines/{$line['id']}";
    act_as($o, $p);
    assert_status(404, http('GET', $url), 'feature off');
    p2_on('commission_disputes');
    assert_contains('Question this', http('GET', '/dashboard/billing/' . $st['id'])['body']);
    assert_contains($b['reference'], http('GET', $url)['body']);
    assert_contains('Choose a reason', http('POST', $url, ['do' => 'open', 'reason' => 'bogus', 'body' => 'It is wrong'])['body']);
    $admin = op_admin();
    $GLOBALS['__mail'] = [];
    http('POST', $url, ['do' => 'open', 'reason' => 'amount', 'body' => 'We agreed <b>less</b>']);
    $d = row('SELECT * FROM commission_disputes');
    assert_eq('open', $d['status']);
    assert_eq('boss@tdd.test', $GLOBALS['__mail'][0]['to']);
    assert_not_contains('We agreed', $GLOBALS['__mail'][0]['html'], 'the text stays in the dashboard');
    assert_contains('&lt;b&gt;less', http('GET', $url)['body']);
    http('POST', $url, ['do' => 'open', 'reason' => 'amount', 'body' => 'Again please']);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM commission_disputes'), 'one per line');

    act_as($admin);
    assert_contains('Rep Stay', http('GET', '/admin/disputes')['body']);
    $au = '/admin/disputes/' . $d['id'];
    assert_contains('up to', http('POST', $au, ['do' => 'accepted', 'credit' => '1000.01', 'body' => 'You are right'])['body']);
    assert_eq('open', val('SELECT status FROM commission_disputes'));
    http('POST', $au, ['do' => 'accepted', 'credit' => '250.00', 'body' => 'You are right']);
    assert_eq('accepted', val('SELECT status FROM commission_disputes'));
    assert_status(200, http('GET', $au));

    $same = row('SELECT * FROM statements WHERE id = ?', [$st['id']]);
    assert_eq('1000.00', $same['total_due'], 'the issued statement never changes');
    $next = generate_statement($p, bill_next());
    $next = generate_statement($p, bill_next());
    assert_eq(['-250.00'], array_column(p0_lines($next, 'dispute'), 'amount'), 'credited once');
    assert_eq('-250.00', $next['total_due']);
    act_as($o, $p);
    assert_contains('next statement', http('GET', $url)['body'], 'drafts are not mentioned to owners');
    $next = issue_statement($next);
    assert_contains($next['number'], http('GET', $url)['body']);
    assert_eq([], p0_lines(generate_statement($p, date('Y-m', strtotime(bill_next() . '-01 +1 month'))), 'dispute'));
    assert_eq('This dispute is closed.', add_dispute_message($d, 'One more thing', (int)$o['id'], false));
}

function test_agreed_credit_is_not_charged_back_or_given_twice_when_the_booking_changes(): void
{
    [$p, $st, $line, $b] = p2_issued();
    $d = p2_dispute($p, $st, $line);
    assert_eq(null, decide_dispute($d, 'accepted', '400.00', 'Agreed with you', (int)op_admin()['id']));
    $b = record_payment($b, $b['total'], 'cash', null, null);
    cancel_booking($b, 'guest', 'gone');
    $next = generate_statement($p, bill_next());
    assert_eq('-1000.00', $next['total_due'], '400 credit + 600 for the cancellation = what was billed');
}

function test_full_credit_survives_a_later_part_refund(): void
{
    [$p, $st, $line, $b] = p2_issued();
    assert_eq(null, decide_dispute(p2_dispute($p, $st, $line), 'accepted', '1000.00', 'Agreed with you', (int)op_admin()['id']));
    $b = record_payment($b, $b['total'], 'cash', null, null);
    record_refund($b, (int)val('SELECT MAX(id) FROM payments'), from_cents(intdiv(to_cents($b['total']), 10)), '', null);
    assert_eq('-1000.00', generate_statement($p, bill_next())['total_due'], 'the booking stays free of commission');
}

function test_disputes_are_separate_per_property_and_per_role(): void
{
    [$p, $st, $line] = p2_issued();
    p2_on('commission_disputes');
    $d = p2_dispute($p, $st, $line);
    $url = "/dashboard/billing/{$st['id']}/lines/{$line['id']}";
    $other = make_property();
    act_as(owner_of($other), $other);
    assert_status(404, http('GET', $url));
    assert_status(404, http('POST', $url, ['do' => 'withdraw']));
    assert_status(403, http('GET', '/admin/disputes/' . $d['id']));
    $front = make_user();
    add_member($p, $front, 'front_desk');
    act_as($front, $p);
    assert_status(403, http('GET', $url));
    assert_eq('open', val('SELECT status FROM commission_disputes'));
    act_as(owner_of($p), $p);
    http('POST', $url, ['do' => 'withdraw']);
    assert_eq('withdrawn', val('SELECT status FROM commission_disputes'));
}

function test_drafts_credits_and_voided_statements_in_disputes(): void
{
    [$p, $rt] = bill_fixture();
    p0_stay($p, $rt);
    $st = generate_statement($p, bill_month());
    $u = (int)owner_of($p)['id'];
    assert_eq(null, open_dispute($st, statement_lines($st)[0], 'amount', 'Too much', $u)[0], 'drafts can\'t be disputed');
    add_statement_adjustment($st, '-50.00', 'goodwill', null);
    $st = issue_statement(row('SELECT * FROM statements WHERE id = ?', [$st['id']]));
    assert_eq(null, open_dispute($st, p0_lines($st, 'manual')[0], 'amount', 'Too much', $u)[0], 'nor can a credit');
    $d = p2_dispute($p, $st, p0_lines($st, 'booking')[0]);
    void_statement($st, 'mistake');
    assert_eq('withdrawn', val('SELECT status FROM commission_disputes WHERE id = ?', [$d['id']]));
}

/* ---------- Setup guide ---------- */

function test_setup_guide_from_empty_to_live(): void
{
    $p = make_property(['slug' => 'new-villa', 'code' => 'NEW', 'status' => 'draft']);
    $o = owner_of($p);
    op_admin();
    act_as($o, $p);
    assert_status(404, http('GET', '/dashboard/setup'), 'feature off');
    assert_status(404, http('GET', '/new-villa'), 'feature off: no preview');
    p2_on('setup_guide');
    assert_contains('Add your rooms', http('GET', '/dashboard/setup')['body']);
    assert_eq('/dashboard/setup', http('GET', '/dashboard')['location'], 'opens first');
    http('GET', '/dashboard/setup?later=1');
    assert_contains('/dashboard/setup', http('GET', '/dashboard')['body']);
    http('POST', '/dashboard/setup', ['do' => 'golive']);
    assert_eq(null, p2_refresh($p)['golive_requested_at'], 'too early');

    q("UPDATE properties SET email = 'hi@new.test', phone = '+94 77 000 0000', cancellation_policy = 'None' WHERE id = ?", [$p['id']]);
    $rt = make_room_type($p, 'Room');
    make_unit($p, $rt, 'R1');
    make_gateway($p, 'pay_at_property', [], [], 1, 'live');
    http('POST', '/dashboard/setup', ['do' => 'skip', 'step' => 'rooms']);
    http('POST', '/dashboard/setup', ['do' => 'skip', 'step' => 'channels']);
    http('POST', '/dashboard/setup', ['do' => 'skip', 'step' => 'online']);
    assert_eq(['channels', 'online'], array_column(rows('SELECT step FROM onboarding_progress'), 'step'), 'only steps that allow it');
    assert_eq(['Make a test booking'], onboarding_missing(onboarding_steps(p2_refresh($p))));

    $p = p2_refresh($p);
    $page = http('GET', '/new-villa');
    assert_status(200, $page);
    assert_contains('Private preview', $page['body']);
    assert_contains('noindex', $page['body']);
    [$search] = validate_search($p, ['check_in' => p0_day(10), 'check_out' => p0_day(12), 'adults' => '2', 'children' => '0']);
    $b = create_hold($p, $search, [$rt => 1], ['name' => 'Me', 'email' => 'me@new.test', 'phone' => '+94 1'], 'website', ['is_test' => true]);
    http('POST', '/new-villa/review/' . $b['manage_token'], ['gateway' => 'pay_at_property']);
    confirm_booking(reload_booking($b), ['method' => 'pay_at_property']);
    $GLOBALS['__mail'] = [];
    http('POST', '/dashboard/setup', ['do' => 'golive']);
    http('POST', '/dashboard/setup', ['do' => 'golive']);
    assert_eq(['boss@tdd.test'], array_column($GLOBALS['__mail'], 'to'), 'asked once');

    assert_status(403, http('POST', '/admin/properties/' . $p['id'] . '/go-live'));
    act_as(op_admin_again());
    assert_contains('Go live', http('GET', '/admin/properties/' . $p['id'])['body']);
    http('POST', '/admin/properties/' . $p['id'] . '/go-live');
    assert_eq('active', p2_refresh($p)['status']);
    assert_eq('cancelled', reload_booking($b)['status']);
    assert_eq([], blocks_of($b), 'dates are free again');
}

function test_preview_is_private_and_its_bookings_are_marked_as_tests(): void
{
    p2_on('setup_guide');
    $p = make_property(['slug' => 'secret-villa', 'status' => 'draft']);
    assert_status(404, http('GET', '/secret-villa'), 'visitors');
    act_as(owner_of(make_property()));
    assert_status(404, http('GET', '/secret-villa'), 'another property\'s owner');
    act_as(owner_of($p));
    assert_status(200, http('GET', '/secret-villa'));
    assert_status(404, http('GET', '/secret-villa/sitemap.xml'));
    $rt = make_room_type($p, 'Room');
    make_unit($p, $rt, 'R1');
    http('POST', '/secret-villa/details?' . http_build_query(stay_q() + ['qty' => [$rt => '1']]), guest_post());
    assert_eq(1, (int)val('SELECT is_test FROM bookings WHERE property_id = ?', [$p['id']]));
    q("UPDATE properties SET status = 'suspended' WHERE id = ?", [$p['id']]);
    assert_status(404, http('GET', '/secret-villa'), 'suspended is closed for everyone');
}

function test_test_bookings_are_never_billed(): void
{
    [$p, $rt] = bill_fixture();
    $b = p0_stay($p, $rt);
    q('UPDATE bookings SET is_test = 1 WHERE id = ?', [$b['id']]);
    assert_eq('0.00', generate_statement($p, bill_month())['total_due']);
    assert_contains('Test', booking_status_badge(reload_booking($b)));
}

/* ---------- Demo ---------- */

function test_demo_has_samples_and_the_reset_only_touches_it(): void
{
    [$real, $rt] = rep_fixture();
    $keep = record_payment(p0_stay($real, $rt), '100.00', 'cash', null, null);
    op_admin();
    $GLOBALS['__mail'] = [];
    $p = create_demo_property();
    $pid = (int)$p['id'];
    assert_eq($pid, (int)create_demo_property()['id'], 'only one');
    $n = (int)val('SELECT COUNT(*) FROM bookings WHERE property_id = ?', [$pid]);
    assert_eq(14, $n);
    assert_eq(2, (int)val("SELECT COUNT(*) FROM bookings WHERE property_id = ? AND status = 'checked_in'", [$pid]));
    assert_eq([], recon_find($pid), 'the sample money adds up');
    q('DELETE FROM availability_blocks WHERE property_id = ?', [$pid]);
    q("UPDATE bookings SET guest_name = 'Changed' WHERE property_id = ?", [$pid]);
    assert_eq(1, reset_demo_properties());
    assert_eq($n, (int)val('SELECT COUNT(*) FROM bookings WHERE property_id = ?', [$pid]));
    assert_eq(0, (int)val("SELECT COUNT(*) FROM bookings WHERE guest_name = 'Changed'"));
    assert_eq([], $GLOBALS['__mail'], 'no emails');
    assert_eq(0, (int)val("SELECT COUNT(*) FROM activity_logs WHERE property_id = ? AND action LIKE 'booking%'", [$pid]));
    assert_eq('confirmed', reload_booking($keep)['status']);
    assert_throws(fn() => reset_demo_property((int)$real['id']), 'a real property is refused');
    assert_eq(1, (int)val('SELECT COUNT(*) FROM payments WHERE property_id = ?', [$real['id']]));
}

function test_demo_login_can_look_but_not_change(): void
{
    $real = make_property(['name' => 'Real Hotel']);
    assert_status(404, http('GET', '/demo'));
    $p = create_demo_property();
    assert_status(404, http('GET', '/demo'), 'the link starts off');
    set_platform_setting('demo_open', '1');
    assert_contains('Look around the demo', http('GET', '/demo')['body']);
    add_member($real, demo_user(), 'owner'); // someone invites the shared login to a real property
    assert_eq('/dashboard', http('POST', '/demo')['location']);
    foreach (['', '/bookings', '/calendar', '/rates', '/rooms', '/reports', '/team', '/settings', '/settings/payments', '/channels', '/billing'] as $page) assert_status(200, http('GET', '/dashboard' . $page), $page);
    assert_not_contains('Real Hotel', http('GET', '/dashboard')['body']);
    assert_status(403, http('POST', '/dashboard/switch', ['property_id' => (string)$real['id']]));
    $before = p2_refresh($p);
    $b = row("SELECT * FROM bookings WHERE property_id = ? AND status = 'confirmed' ORDER BY id LIMIT 1", [$p['id']]);
    http('POST', '/dashboard/bookings/' . $b['id'], ['do' => 'cancel', 'reason' => 'x']);
    http('POST', '/dashboard/settings', ['name' => 'Hacked']);
    http('POST', '/dashboard/team', ['do' => 'invite', 'name' => 'A', 'email' => 'a@b.test', 'role' => 'owner']);
    http('POST', '/account', ['name' => 'Hacked']);
    assert_eq('confirmed', reload_booking($b)['status']);
    assert_eq($before, p2_refresh($p));
    assert_eq(null, row("SELECT id FROM users WHERE email = 'a@b.test'"));
    assert_eq('Demo Visitor', demo_user()['name']);
    assert_status(403, http('GET', '/admin'));
    http('POST', '/forgot-password', ['email' => DEMO_EMAIL]);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM password_tokens'));
    http('POST', '/logout');
    act_as(owner_of($real), $real);
    http('POST', '/demo');
    assert_contains('Real Hotel', http('GET', '/dashboard')['body'], 'a real login is never swapped');
}

function test_demo_takes_no_online_payment_and_stays_out_of_search_and_totals(): void
{
    $p = create_demo_property();
    make_gateway($p, 'payhere', ['merchant_id' => PH_MERCHANT], ['merchant_secret' => PH_SECRET], 1, 'live');
    assert_eq(['pay_at_property'], array_keys(checkout_gateways($p)));
    assert_eq(null, gateway_for($p, 'payhere'));
    $page = http('GET', '/' . DEMO_SLUG)['body'];
    assert_contains('This is a demo', $page);
    assert_contains('noindex', $page);
    assert_status(404, http('GET', '/' . DEMO_SLUG . '/sitemap.xml'));
    assert_not_contains(DEMO_SLUG, http('GET', '/robots.txt')['body']);
    q('UPDATE properties SET plan_id = ? WHERE id = ?', [insert('plans', ['name' => 'P', 'billing_type' => 'monthly', 'monthly_fee_lkr' => '5000', 'created_at' => now(), 'updated_at' => now()]), $p['id']]);
    assert_eq(0, generate_all_statements());
    act_as(op_admin());
    $ref = val('SELECT reference FROM bookings WHERE property_id = ? LIMIT 1', [$p['id']]);
    assert_not_contains($ref, http('GET', '/admin/bookings')['body']);
    assert_status(200, http('GET', '/admin/demo'));
    assert_status(200, http('GET', '/admin/billing'));
}

function test_demo_booking_page_never_keeps_a_visitors_details(): void
{
    $p = create_demo_property();
    $rt = (int)val("SELECT id FROM room_types WHERE property_id = ? AND slug = 'garden-room'", [$p['id']]);
    $res = http('POST', '/demo-villa/details?' . http_build_query(stay_q(50, 3) + ['qty' => [$rt => '1']]), guest_post(['name' => 'Real Person', 'email' => 'real@person.test', 'special_requests' => 'secret']));
    $b = row('SELECT * FROM bookings WHERE property_id = ? ORDER BY id DESC LIMIT 1', [$p['id']]);
    assert_contains('/review/' . $b['manage_token'], (string)$res['location']);
    assert_eq(['Demo Guest', null], [$b['guest_name'], $b['special_requests']]);
    assert_not_contains('person.test', $b['guest_email']);
}

function test_nightly_job_runs_every_new_step(): void
{
    create_demo_property();
    p2_issued();
    $out = run_daily_jobs();
    assert_eq('ok', val("SELECT status FROM job_runs WHERE job = 'daily' ORDER BY id DESC LIMIT 1"), $out);
}

function test_brand_on_owner_screens_and_emails(): void
{
    foreach (['/login', '/forgot-password'] as $u) {
        $body = http('GET', $u)['body'];
        assert_contains('Isthoppu', $body);
        assert_not_contains('TDD', $body);
    }
    [$p, $st] = p2_issued();
    act_as(owner_of($p), $p);
    foreach (['', '/billing', '/billing/' . $st['id'], '/settings/payments', '/team', '/channels'] as $u) assert_not_contains('TDD ', http('GET', '/dashboard' . $u)['body'], $u);
    act_as(op_admin());
    foreach (['', '/properties', '/plans', '/domains', '/billing', '/features', '/health'] as $u) assert_not_contains('TDD ', http('GET', '/admin' . $u)['body'], $u);
}
