<?php
declare(strict_types=1);

function test_login_and_logout(): void
{
    $p = make_property();
    $u = make_user(['email' => 'owner@example.com']);
    add_member($p, $u, 'owner');
    assert_status(200, http('GET', '/login'));
    $res = http('POST', '/login', ['email' => 'Owner@Example.com', 'password' => 'correct-horse-battery']);
    assert_eq('/dashboard', $res['location']);
    assert_eq((int)$u['id'], $_SESSION['uid']);
    assert_status(200, http('GET', '/dashboard'));
    http('POST', '/logout');
    assert_true(empty($_SESSION['uid']), 'signed out');
    assert_status(302, http('GET', '/dashboard'));
}

function test_super_admin_lands_on_admin(): void
{
    make_user(['email' => 'boss@example.com', 'is_super_admin' => 1]);
    assert_eq('/admin', http('POST', '/login', ['email' => 'boss@example.com', 'password' => 'correct-horse-battery'])['location']);
}

function test_wrong_password_fails_and_is_throttled(): void
{
    make_user(['email' => 'owner@example.com']);
    $res = http('POST', '/login', ['email' => 'owner@example.com', 'password' => 'nope']);
    assert_status(200, $res);
    assert_contains('don&#039;t match', $res['body']);
    for ($i = 0; $i < 8; $i++) http('POST', '/login', ['email' => 'owner@example.com', 'password' => 'nope']);
    $res = http('POST', '/login', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
    assert_contains('Too many attempts', $res['body'], 'locked even with the right password');
}

function test_next_redirect_only_allows_local_paths(): void
{
    $u = make_user(['email' => 'a@example.com']);
    add_member(make_property(), $u, 'owner');
    assert_eq('/dashboard/team', http('POST', '/login', ['email' => 'a@example.com', 'password' => 'correct-horse-battery', 'next' => '/dashboard/team'])['location']);
    http('POST', '/logout');
    assert_eq('/dashboard', http('POST', '/login', ['email' => 'a@example.com', 'password' => 'correct-horse-battery', 'next' => '//evil.example'])['location']);
}

function test_password_reset_flow_is_single_use(): void
{
    $u = make_user(['email' => 'forgot@example.com']);
    add_member(make_property(), $u, 'owner');
    $res = http('POST', '/forgot-password', ['email' => 'forgot@example.com']);
    assert_contains('If <b>forgot@example.com</b> has an account', $res['body']);
    preg_match('/token=([a-f0-9]{64})/', $GLOBALS['__mail'][0]['html'], $m);
    $token = $m[1];
    $res = http('POST', '/reset-password', ['token' => $token, 'password' => 'brand-new-password', 'password_confirm' => 'brand-new-password']);
    assert_status(302, $res);
    $fresh = row('SELECT * FROM users WHERE id = ?', [$u['id']]);
    assert_true(password_verify('brand-new-password', $fresh['password_hash']));
    http('POST', '/logout');
    $again = http('GET', '/reset-password?token=' . $token);
    assert_contains('This link has expired', $again['body'], 'token used once');
}

function test_unknown_email_reset_looks_the_same_and_sends_nothing(): void
{
    $res = http('POST', '/forgot-password', ['email' => 'nobody@example.com']);
    assert_contains('If <b>nobody@example.com</b> has an account', $res['body']);
    assert_eq(0, count($GLOBALS['__mail']));
}

function test_invite_sets_first_password(): void
{
    $p = make_property(['name' => 'Invite Place']);
    [$user, $link] = add_user_to_property((int)$p['id'], 'Ivy', 'ivy@example.com', 'manager');
    assert_true($link !== null);
    $token = substr($link, strpos($link, 'token=') + 6);
    assert_status(200, http('GET', '/invite?token=' . $token));
    assert_status(200, http('POST', '/invite', ['token' => $token, 'password' => 'short', 'password_confirm' => 'short']), 'too short re-shows form');
    $res = http('POST', '/invite', ['token' => $token, 'password' => 'a-good-long-password', 'password_confirm' => 'a-good-long-password']);
    assert_eq('/dashboard', $res['location']);
    assert_contains('Invite Place', http('GET', '/dashboard')['body']);
}

function test_old_sessions_end_after_password_change(): void
{
    $u = make_user();
    add_member(make_property(), $u, 'owner');
    act_as($u);
    assert_status(200, http('GET', '/dashboard'));
    set_user_password((int)$u['id'], 'another-new-password');
    assert_status(302, http('GET', '/dashboard'), 'stale session is signed out');
}

function test_seed_creates_demo_property_as_specified(): void
{
    seed_amenities();
    $pass = seed_super_admin('admin@example.com');
    assert_true(strlen((string)$pass) >= 16);
    $demo = seed_demo_property();
    $p = row("SELECT * FROM properties WHERE slug = 'serendib-hills'");
    assert_eq(['Serendib Hills Villa', 'villa', 'active', 'Ella', 'Badulla', '18.00', '10.00', 'percent', '30.00', '14:00:00', '11:00:00'],
        [$p['name'], $p['type'], $p['status'], $p['city'], $p['district'], $p['vat_percent'], $p['service_charge_percent'], $p['deposit_type'], $p['deposit_percent'], $p['check_in_time'], $p['check_out_time']]);
    $types = rows('SELECT rt.name, rt.base_rate, rt.max_adults, rt.max_children, rt.max_occupancy, (SELECT COUNT(*) FROM units u WHERE u.room_type_id = rt.id) AS units FROM room_types rt WHERE property_id = ? ORDER BY sort_order', [$p['id']]);
    assert_eq('Garden Room|18000.00|2|1|2', implode('|', [$types[0]['name'], $types[0]['base_rate'], $types[0]['max_adults'], $types[0]['max_children'], $types[0]['units']]));
    assert_eq('Hill View Suite|28000.00|2|2|2', implode('|', [$types[1]['name'], $types[1]['base_rate'], $types[1]['max_adults'], $types[1]['max_children'], $types[1]['units']]));
    assert_eq('Entire Villa|85000.00|8|1', implode('|', [$types[2]['name'], $types[2]['base_rate'], $types[2]['max_occupancy'], $types[2]['units']]));
    $high = row("SELECT * FROM rate_seasons WHERE property_id = ? AND name = 'High season' AND room_type_id = (SELECT id FROM room_types WHERE slug = 'garden-room') ORDER BY start_date LIMIT 1", [$p['id']]);
    assert_eq(['23400.00', 2], [$high['nightly_rate'], (int)$high['min_nights']], 'high season +30%, min 2 nights');
    assert_eq('12-15', substr($high['start_date'], 5));
    assert_eq('04-15', substr($high['end_date'], 5));
    assert_eq('demo@thedifferencedigital.com', $demo['owner_email']);
    assert_eq(null, seed_demo_property(), 'second run is a no-op');
    assert_eq(null, seed_super_admin('admin@example.com'), 'existing admin untouched');
}

function test_system_endpoints_need_the_key(): void
{
    putenv('SYSTEM_KEY=' . str_repeat('k', 40));
    try {
        assert_status(404, http('POST', '/_system/migrate'));
        assert_status(404, http('POST', '/_system/migrate', [], 'booking.test', ['X-System-Key' => 'wrong']));
        $res = http('POST', '/_system/migrate', [], 'booking.test', ['X-System-Key' => str_repeat('k', 40)]);
        assert_status(200, $res);
        assert_contains('Nothing to migrate', $res['body']);
    } finally {
        putenv('SYSTEM_KEY');
    }
}
