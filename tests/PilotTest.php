<?php
declare(strict_types=1);

// Phase 3: two-step sign-in and the nightly booking pace picture.

const P3_PASS = 'correct-horse-battery';
// Switches two-step on for a user. Returns [secret, recovery codes].
function p3_on(array $u): array
{
    $secret = new_totp_secret();
    $codes = enable_two_step($u, $secret, totp_code($secret, totp_step()));
    q('UPDATE users SET totp_last_step = 0 WHERE id = ?', [$u['id']]);
    return [$secret, $codes];
}
function p3_login(array $u, array $o = []): array { return http('POST', '/login', $o + ['email' => $u['email'], 'password' => P3_PASS]); }
function p3_signed_in(): bool { return http('GET', '/account')['status'] === 200; }

function test_totp_codes_match_the_published_examples(): void
{
    $s = base32_encode_bytes('12345678901234567890');
    assert_eq('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $s);
    foreach ([59 => '287082', 1111111109 => '081804', 1234567890 => '005924', 20000000000 => '353130'] as $t => $code) assert_eq($code, totp_code($s, intdiv($t, 30)));
    $b = random_bytes(20);
    assert_eq($b, base32_decode_text(base32_encode_bytes($b)));
}

function test_two_step_is_set_up_from_my_account(): void
{
    $u = op_admin();
    act_as($u);
    assert_eq('warn', health_checks()['two_step'][1]);
    http('POST', '/account/two-step', ['do' => 'start', 'current_password' => 'wrong']);
    assert_true(empty($_SESSION['totp_new']), 'needs the password');
    http('POST', '/account/two-step', ['do' => 'start', 'current_password' => P3_PASS]);
    $page = http('GET', '/account/two-step')['body'];
    assert_true(preg_match('/secret=([A-Z2-7]{32})&amp;/', $page, $m) === 1, 'key is shown');
    assert_not_contains($m[1], (string)$_SESSION['totp_new'], 'the key is encrypted in the session');
    $wrong = totp_code($m[1], totp_step() + 50);
    assert_contains('isn&#039;t right', http('POST', '/account/two-step', ['do' => 'confirm', 'code' => $wrong])['body']);
    assert_false(two_step_on(row('SELECT * FROM users WHERE id = ?', [$u['id']])));
    $res = http('POST', '/account/two-step', ['do' => 'confirm', 'code' => totp_code($m[1], totp_step())]);
    assert_eq(10, preg_match_all('/[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}/', $res['body'], $c));
    assert_true(p3_signed_in(), 'this device stays signed in');
    assert_not_contains($c[0][0], http('GET', '/account/two-step')['body'], 'codes are shown once');
    $saved = row('SELECT * FROM users WHERE id = ?', [$u['id']]);
    assert_not_contains($m[1], (string)$saved['totp_secret']);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM activity_logs WHERE meta LIKE ?', ['%' . $m[1] . '%']));
    assert_eq('ok', health_checks()['two_step'][1]);
}

function test_password_alone_does_not_sign_in_when_two_step_is_on(): void
{
    $u = op_admin();
    [$secret] = p3_on($u);
    assert_eq('/login/code', p3_login($u, ['next' => '/admin/health'])['location']);
    assert_false(p3_signed_in());
    assert_status(302, http('GET', '/admin'));
    assert_status(200, http('GET', '/login/code'));
    assert_contains('right', http('POST', '/login/code', ['code' => totp_code($secret, totp_step() + 50)])['body']);
    assert_false(p3_signed_in());
    $code = totp_code($secret, totp_step());
    assert_eq('/admin/health', http('POST', '/login/code', ['code' => substr($code, 0, 3) . ' ' . substr($code, 3)])['location']);
    assert_true(p3_signed_in());
    http('POST', '/logout');
    p3_login($u);
    http('POST', '/login/code', ['code' => $code]);
    assert_false(p3_signed_in(), 'the same code never works twice');
}

function test_recovery_codes_work_once_and_only_for_their_owner(): void
{
    $u = op_admin();
    [, $codes] = p3_on($u);
    $other = make_user();
    p3_on($other);
    p3_login($other);
    http('POST', '/login/code', ['code' => $codes[0]]);
    assert_false(p3_signed_in());
    foreach ([[$codes[0], true], [$codes[0], false], [strtoupper($codes[1]), true]] as [$c, $ok]) {
        act_as(null);
        p3_login($u);
        http('POST', '/login/code', ['code' => $c]);
        assert_eq($ok, p3_signed_in());
    }
}

function test_two_step_limits_guesses_and_time(): void
{
    $u = op_admin();
    [$secret] = p3_on($u);
    p3_login($u);
    for ($i = 0; $i < TWO_STEP_TRIES; $i++) http('POST', '/login/code', ['code' => 'nope']);
    assert_contains('Too many wrong codes', http('POST', '/login/code', ['code' => totp_code($secret, totp_step())])['body']);
    assert_false(p3_signed_in());
    q("DELETE FROM activity_logs WHERE action = 'auth.code_failed'");
    $_SESSION['two_step']['until'] = time() - 1;
    assert_eq('/login', http('POST', '/login/code', ['code' => totp_code($secret, totp_step())])['location']);
    assert_false(p3_signed_in());
    assert_eq('/login', http('GET', '/login/code')['location'], 'no password yet');
}

function test_password_reset_does_not_skip_the_second_step(): void
{
    $u = op_admin();
    [$secret] = p3_on($u);
    $new = 'another-long-password';
    $res = http('POST', '/reset-password', ['token' => create_password_token((int)$u['id'], 'reset'), 'password' => $new, 'password_confirm' => $new]);
    assert_eq('/login/code', $res['location']);
    assert_false(p3_signed_in());
    http('POST', '/login/code', ['code' => totp_code($secret, totp_step())]);
    assert_true(p3_signed_in());
}

function test_switching_two_step_on_or_off_ends_other_sessions(): void
{
    $u = op_admin();
    act_as($u);
    $old = $_SESSION;
    q("UPDATE users SET remember_token = 'x' WHERE id = ?", [$u['id']]);
    [$secret] = p3_on($u);
    assert_eq(null, val('SELECT remember_token FROM users WHERE id = ?', [$u['id']]));
    $_SESSION = $old;
    assert_false(p3_signed_in());
    act_as($u);
    http('POST', '/account/two-step', ['do' => 'off', 'current_password' => P3_PASS, 'code' => 'nope']);
    http('POST', '/account/two-step', ['do' => 'off', 'current_password' => 'wrong', 'code' => totp_code($secret, totp_step())]);
    assert_true(two_step_on(row('SELECT * FROM users WHERE id = ?', [$u['id']])), 'needs both');
    $GLOBALS['__mail'] = [];
    http('POST', '/account/two-step', ['do' => 'off', 'current_password' => P3_PASS, 'code' => totp_code($secret, totp_step())]);
    assert_false(two_step_on(row('SELECT * FROM users WHERE id = ?', [$u['id']])));
    assert_true(p3_signed_in());
    assert_eq(1, count($GLOBALS['__mail']));
    act_as(null);
    assert_eq('/admin', p3_login($u)['location'], 'password only again');
}

function test_booking_pace_keeps_each_day_and_each_property_apart(): void
{
    [$p, $rt] = rep_fixture();
    $b = p0_stay($p, $rt);
    $other = make_property();
    make_property(['status' => 'draft']);
    stats_rebuild_all();
    $today = property_today($p);
    q('INSERT INTO booking_pace_daily (property_id, taken_on, stay_date, nights_sold, currency) VALUES (?, ?, ?, 9, ?)', [$p['id'], add_days($today, -1), $b['check_in'], 'LKR']);
    assert_eq(2, save_booking_pace_all(), 'drafts are left out');
    save_booking_pace_all();
    $get = fn() => rows('SELECT * FROM booking_pace_daily WHERE property_id = ? AND taken_on = ? ORDER BY stay_date', [$p['id'], $today]);
    $rows = $get();
    assert_eq([$today, $b['check_in']], array_column($rows, 'stay_date'), 'today and the booked night, once');
    assert_eq([0, 1], array_map('intval', array_column($rows, 'nights_sold')));
    assert_true((float)$rows[1]['room_revenue'] > 0);
    assert_eq(0, (int)val('SELECT COALESCE(SUM(nights_sold), 0) FROM booking_pace_daily WHERE property_id = ?', [$other['id']]));
    cancel_booking($b, 'guest', 'x');
    stats_rebuild_all();
    save_booking_pace_all();
    assert_eq([$today], array_column($get(), 'stay_date'), 'the same day is replaced');
    assert_eq(9, (int)val('SELECT nights_sold FROM booking_pace_daily WHERE property_id = ? AND taken_on = ?', [$p['id'], add_days($today, -1)]), 'earlier days stay');
}

function test_nightly_job_saves_booking_pace(): void
{
    [$p, $rt] = rep_fixture();
    p0_stay($p, $rt);
    run_daily_jobs();
    assert_eq('ok', val("SELECT status FROM job_runs WHERE job = 'daily' ORDER BY id DESC LIMIT 1"));
    assert_eq(2, (int)val('SELECT COUNT(*) FROM booking_pace_daily WHERE property_id = ?', [$p['id']]));
}

function test_setup_guide_asks_for_one_paid_test_booking_per_online_gateway(): void
{
    $p = make_property(['slug' => 'gw-villa', 'status' => 'draft']);
    $rt = make_room_type($p, 'Room');
    $unit = make_unit($p, $rt, 'R1');
    make_gateway($p, 'pay_at_property', [], [], 1, 'live');
    $steps = fn() => onboarding_steps(row('SELECT * FROM properties WHERE id = ?', [$p['id']]));
    assert_eq([], array_filter(array_keys($steps()), fn($k) => str_starts_with($k, 'pay_')), 'pay at property needs no payment test');
    make_gateway($p, 'payhere', ['merchant_id' => PH_MERCHANT], ['merchant_secret' => PH_SECRET]);
    assert_false($steps()['pay_payhere']['done']);
    assert_contains('Test a PayHere payment', implode(',', onboarding_missing($steps())));
    $pay = function (int $bid, string $status, int $applied = 1) use ($p) {
        insert('payments', ['property_id' => $p['id'], 'booking_id' => $bid, 'provider' => 'payhere', 'provider_payment_id' => 'T' . random_token(4), 'amount' => '10.00', 'currency' => 'LKR',
            'status' => $status, 'applied' => $applied, 'created_at' => now(), 'updated_at' => now()]);
    };
    $real = make_booking($p, $rt, $unit, p0_day(5), p0_day(6));
    $test = make_booking($p, $rt, $unit, p0_day(8), p0_day(9));
    q('UPDATE bookings SET is_test = 1 WHERE id = ?', [$test]);
    $pay($real, 'success');
    $pay($test, 'failed');
    $pay($test, 'success', 0);
    assert_false($steps()['pay_payhere']['done'], 'needs an applied success on a test booking');
    $other = make_property();
    $ob = make_booking($other, make_room_type($other), make_unit($other, make_room_type($other)), p0_day(5), p0_day(6));
    q('UPDATE bookings SET is_test = 1 WHERE id = ?', [$ob]);
    insert('payments', ['property_id' => $other['id'], 'booking_id' => $ob, 'provider' => 'payhere', 'provider_payment_id' => 'OTHER', 'amount' => '10.00', 'currency' => 'LKR', 'status' => 'success', 'applied' => 1, 'created_at' => now(), 'updated_at' => now()]);
    assert_false($steps()['pay_payhere']['done'], 'another property\'s payment doesn\'t count');
    $pay($test, 'success');
    assert_true($steps()['pay_payhere']['done']);
    assert_false(skip_onboarding_step(row('SELECT * FROM properties WHERE id = ?', [$p['id']]), 'pay_payhere', true, 1), 'it can\'t be skipped');
}

function test_setup_guide_opens_first_and_online_payments_can_wait(): void
{
    save_feature('setup_guide', 'on', []);
    $p = make_property(['status' => 'draft']);
    $o = owner_of($p);
    act_as($o, $p);
    assert_eq('/dashboard/setup', http('GET', '/dashboard')['location']);
    $page = http('GET', '/dashboard/setup')['body'];
    assert_contains('Add contact details', $page);
    assert_contains('Go to the dashboard for now', $page);
    assert_eq('/dashboard', http('GET', '/dashboard/setup?later=1')['location']);
    assert_status(200, http('GET', '/dashboard'), 'until the next sign-in');
    act_as($o, $p);
    assert_eq('/dashboard/setup', http('GET', '/dashboard')['location'], 'signing in again opens it');
    $front = make_user();
    add_member($p, $front, 'front_desk');
    act_as($front, $p);
    assert_status(200, http('GET', '/dashboard'), 'front desk never gets it');

    make_gateway($p, 'pay_at_property', [], [], 1, 'live');
    make_gateway($p, 'bank_transfer', ['bank_name' => 'BOC', 'account_name' => 'Walawwa', 'account_number' => '123'], [], 1, 'live');
    $steps = fn() => onboarding_steps(row('SELECT * FROM properties WHERE id = ?', [$p['id']]));
    assert_true($steps()['payments']['done']);
    assert_contains('Take card payments online', implode(',', onboarding_missing($steps())));
    act_as($o, $p);
    http('POST', '/dashboard/setup', ['do' => 'skip', 'step' => 'online']);
    assert_true($steps()['online']['skipped']);
    assert_not_contains('Take card payments online', implode(',', onboarding_missing($steps())));
    assert_contains('add this later', http('GET', '/dashboard/setup')['body']);
    make_gateway($p, 'payhere', ['merchant_id' => PH_MERCHANT], ['merchant_secret' => PH_SECRET]);
    assert_true($steps()['online']['done']);
    assert_contains('Test a PayHere payment', implode(',', onboarding_missing($steps())), 'adding one later brings its test back');
}

function test_super_admin_deletes_only_a_property_without_real_business(): void
{
    $p = create_demo_property(); // lots of related rows: rooms, rates, photos, bookings, payments
    $pid = (int)$p['id'];
    q("UPDATE properties SET is_demo = 0, status = 'draft' WHERE id = ?", [$pid]);
    q('UPDATE bookings SET is_test = 1 WHERE property_id = ?', [$pid]);
    $keep = make_property(['slug' => 'keep-me']);
    $kr = make_room_type($keep);
    make_booking($keep, $kr, make_unit($keep, $kr), p0_day(3), p0_day(4));
    $o = owner_of($p);
    act_as($o, $p);
    assert_status(403, http('POST', "/admin/properties/$pid/delete", ['confirm' => DEMO_SLUG]));
    $admin = op_admin();
    act_as($admin);
    assert_contains('Delete for good', http('GET', "/admin/properties/$pid")['body']);
    http('POST', "/admin/properties/$pid/delete", ['confirm' => 'wrong']);
    assert_true((bool)val('SELECT id FROM properties WHERE id = ?', [$pid]), 'needs the address typed');
    q('UPDATE bookings SET is_test = 0 WHERE property_id = ? LIMIT 1', [$pid]);
    http('POST', "/admin/properties/$pid/delete", ['confirm' => DEMO_SLUG]);
    assert_true((bool)val('SELECT id FROM properties WHERE id = ?', [$pid]), 'a real booking keeps it');
    q('UPDATE bookings SET is_test = 1 WHERE property_id = ?', [$pid]);
    $logs = (int)val('SELECT COUNT(*) FROM activity_logs');
    assert_eq('/admin/properties', http('POST', "/admin/properties/$pid/delete", ['confirm' => DEMO_SLUG])['location']);
    assert_eq(null, val('SELECT id FROM properties WHERE id = ?', [$pid]));
    foreach (rows("SELECT table_name AS t FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'property_id' AND table_name <> 'activity_logs'") as $r)
        assert_eq(0, (int)val('SELECT COUNT(*) FROM `' . $r['t'] . '` WHERE property_id = ?', [$pid]), $r['t']);
    assert_true((int)val('SELECT COUNT(*) FROM activity_logs') > $logs, 'history is kept and the delete is logged');
    assert_eq(1, (int)val('SELECT COUNT(*) FROM bookings WHERE property_id = ?', [$keep['id']]), 'other properties untouched');
    assert_true((bool)val('SELECT id FROM users WHERE id = ?', [$o['id']]), 'the owner keeps their login');
    act_as($o);
    assert_status(403, http('GET', '/dashboard'));

    assert_eq('A live property can\'t be deleted. Suspend it instead.', delete_property_problem($keep));
    assert_contains('demo', delete_property_problem(create_demo_property()));
}
