<?php
declare(strict_types=1);

// Self sign-up at /join and the admin sign-ups list.

function su_form(array $o = []): array
{
    return $o + ['name' => 'Ruwan Fernando', 'email' => 'ruwan@example.com', 'phone' => '0771234567', 'property_name' => 'Sunset Villa Galle',
        'property_type' => 'villa', 'city' => 'Galle', 'rooms' => '4', 'agree' => '1'];
}

function test_join_is_closed_until_on_for_everyone(): void
{
    assert_status(404, http('GET', '/join'));
    save_feature('self_signup', 'selected', []);
    assert_status(404, http('GET', '/join'), 'selected is not enough');
    http('POST', '/join', su_form());
    assert_eq(0, (int)val('SELECT COUNT(*) FROM properties'));
    save_feature('self_signup', 'on', []);
    assert_contains('List your property', http('GET', '/join')['body']);
}

function test_signup_creates_draft_property_owner_and_link(): void
{
    save_feature('self_signup', 'on', []);
    make_user(['email' => 'boss@example.com', 'is_super_admin' => 1]);
    $GLOBALS['__mail'] = [];
    $res = http('POST', '/join', su_form());
    assert_contains('Check your email', $res['body']);
    $p = row('SELECT * FROM properties');
    assert_eq('draft', $p['status']);
    assert_eq('sunset-villa-galle', $p['slug']);
    assert_eq('SUV', $p['code']);
    $u = row('SELECT * FROM users WHERE email = ?', ['ruwan@example.com']);
    assert_eq(null, $u['password_hash']);
    assert_eq('owner', val('SELECT role FROM property_users WHERE property_id = ? AND user_id = ?', [$p['id'], $u['id']]));
    assert_eq(1, (int)val("SELECT COUNT(*) FROM password_tokens WHERE user_id = ? AND purpose = 'invite'", [$u['id']]));
    $to = array_column($GLOBALS['__mail'], 'to');
    assert_true(in_array('ruwan@example.com', $to, true), 'owner emailed');
    assert_true(in_array('boss@example.com', $to, true), 'admins told');
    assert_eq('created', val('SELECT outcome FROM signups'));
    // A second property with the same name gets its own address and code.
    http('POST', '/join', su_form(['email' => 'other@example.com']));
    assert_eq(['sunset-villa-galle', 'sunset-villa-galle-2'], array_column(rows('SELECT slug FROM properties ORDER BY id'), 'slug'));
    assert_eq(2, count(array_unique(array_column(rows('SELECT code FROM properties'), 'code'))));
}

function test_signup_never_takes_over_an_existing_account(): void
{
    save_feature('self_signup', 'on', []);
    $p = make_property(['slug' => 'old-place', 'code' => 'OLD']);
    $owner = owner_of($p);
    $res = http('POST', '/join', su_form(['email' => strtoupper($owner['email'])]));
    assert_contains('Check your email', $res['body'], 'same answer as a new sign-up');
    assert_eq(1, (int)val('SELECT COUNT(*) FROM properties'), 'no property attached to someone else');
    assert_eq(1, (int)val('SELECT COUNT(*) FROM property_users WHERE user_id = ?', [$owner['id']]));
    assert_eq('existing_account', val('SELECT outcome FROM signups'));
}

function test_signup_validation_bot_trap_and_limits(): void
{
    save_feature('self_signup', 'on', []);
    http('POST', '/join', su_form(['agree' => '']));
    http('POST', '/join', su_form(['email' => 'not-an-email']));
    http('POST', '/join', su_form(['rooms' => '0']));
    assert_eq(0, (int)val('SELECT COUNT(*) FROM properties'), 'invalid forms create nothing');
    http('POST', '/join', su_form(['website' => 'http://spam.example']));
    assert_eq(0, (int)val('SELECT COUNT(*) FROM properties'), 'bot field');
    for ($i = 1; $i <= 4; $i++) http('POST', '/join', su_form(['email' => "p$i@example.com", 'property_name' => "Place $i"]));
    assert_eq(SIGNUP_LIMIT_IP_HOUR, (int)val('SELECT COUNT(*) FROM properties'), 'limited per address');
    assert_contains('Too many sign-ups', http('POST', '/join', su_form(['email' => 'p9@example.com']))['body']);
}

function test_signups_list_is_super_admin_only_and_resends(): void
{
    save_feature('self_signup', 'on', []);
    http('POST', '/join', su_form());
    $p = row('SELECT * FROM properties');
    $u = row('SELECT * FROM users WHERE email = ?', ['ruwan@example.com']);
    act_as($u, $p);
    assert_true(http('GET', '/admin/signups')['status'] !== 200, 'owner cannot see the list');
    $admin = make_user(['is_super_admin' => 1]);
    act_as($admin);
    $res = http('GET', '/admin/signups');
    assert_status(200, $res);
    assert_contains('Sunset Villa Galle', $res['body']);
    assert_contains('Password not set', $res['body']);
    http('POST', '/admin/signups', ['do' => 'resend', 'signup' => (string)val('SELECT id FROM signups')]);
    assert_eq(2, (int)val("SELECT COUNT(*) FROM password_tokens WHERE user_id = ? AND purpose = 'invite'", [$u['id']]));
}
