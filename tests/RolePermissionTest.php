<?php
declare(strict_types=1);

function setup_role(string $role): array
{
    $p = make_property(['name' => 'Role Villa', 'city' => 'Ella']);
    $u = make_user();
    add_member($p, $u, $role);
    act_as($u, $p);
    return [$p, $u];
}

function test_front_desk_can_use_dashboard_but_not_settings(): void
{
    [$p] = setup_role('front_desk');
    assert_status(200, http('GET', '/dashboard'));
    assert_status(200, http('GET', '/dashboard/bookings'));
    assert_status(200, http('GET', '/dashboard/team'), 'can view team list');
    foreach (['/dashboard/settings', '/dashboard/settings/policies', '/dashboard/settings/branding', '/dashboard/settings/payments'] as $path) {
        assert_status(403, http('GET', $path), "GET $path");
    }
    assert_not_contains('href="/dashboard/settings"', http('GET', '/dashboard')['body'], 'no Settings in the menu');
}

function test_front_desk_cannot_change_settings_payments_or_team(): void
{
    [$p, $u] = setup_role('front_desk');
    assert_status(403, http('POST', '/dashboard/settings', ['city' => 'Hacked', 'country' => 'Sri Lanka']));
    assert_status(403, http('POST', '/dashboard/settings/policies', ['vat_percent' => '99']));
    assert_status(403, http('POST', '/dashboard/settings/payments', ['gateway' => 'payhere', 'config' => ['merchant_id' => '999'], 'secret' => ['merchant_secret' => 'x'], 'mode' => 'live', 'is_enabled' => '1']));
    assert_status(403, http('POST', '/dashboard/team', ['do' => 'invite', 'name' => 'X', 'email' => 'x@example.com', 'role' => 'owner']));
    assert_eq('Ella', val('SELECT city FROM properties WHERE id = ?', [$p['id']]));
    assert_eq(0, (int)val('SELECT COUNT(*) FROM property_payment_gateways WHERE property_id = ?', [$p['id']]));
    assert_eq(1, (int)val('SELECT COUNT(*) FROM property_users WHERE property_id = ?', [$p['id']]));
}

function test_manager_can_change_settings_but_not_team(): void
{
    [$p] = setup_role('manager');
    assert_status(302, http('POST', '/dashboard/settings', ['city' => 'Nuwara Eliya', 'country' => 'Sri Lanka']));
    assert_eq('Nuwara Eliya', val('SELECT city FROM properties WHERE id = ?', [$p['id']]));
    assert_status(200, http('GET', '/dashboard/settings/payments'));
    assert_status(403, http('POST', '/dashboard/team', ['do' => 'invite', 'name' => 'X', 'email' => 'x@example.com', 'role' => 'manager']));
}

function test_owner_can_invite_change_role_and_remove(): void
{
    [$p] = setup_role('owner');
    $res = http('POST', '/dashboard/team', ['do' => 'invite', 'name' => 'New Person', 'email' => 'New@Example.com', 'role' => 'front_desk']);
    assert_status(302, $res);
    $m = row('SELECT pu.* FROM property_users pu JOIN users u ON u.id = pu.user_id WHERE u.email = ?', ['new@example.com']);
    assert_eq('front_desk', $m['role']);
    assert_eq(1, count($GLOBALS['__mail']), 'invite email sent');
    assert_contains('/invite?token=', $GLOBALS['__mail'][0]['html']);

    http('POST', '/dashboard/team', ['do' => 'role', 'membership_id' => (string)$m['id'], 'role' => 'manager']);
    assert_eq('manager', val('SELECT role FROM property_users WHERE id = ?', [$m['id']]));
    http('POST', '/dashboard/team', ['do' => 'remove', 'membership_id' => (string)$m['id']]);
    assert_eq(null, val('SELECT id FROM property_users WHERE id = ?', [$m['id']]));
}

function test_last_owner_cannot_be_removed_or_demoted(): void
{
    [$p, $u] = setup_role('owner');
    $m = (int)val('SELECT id FROM property_users WHERE user_id = ?', [$u['id']]);
    http('POST', '/dashboard/team', ['do' => 'role', 'membership_id' => (string)$m, 'role' => 'manager']);
    http('POST', '/dashboard/team', ['do' => 'remove', 'membership_id' => (string)$m]);
    assert_eq('owner', val('SELECT role FROM property_users WHERE id = ?', [$m]));
}

function test_super_admin_only_pages(): void
{
    $admin = make_user(['is_super_admin' => 1]);
    act_as($admin);
    foreach (['/admin', '/admin/properties', '/admin/properties/new', '/admin/plans', '/admin/plans/new', '/admin/domains', '/admin/activity'] as $path) {
        assert_status(200, http('GET', $path), "GET $path");
    }
}

function test_post_without_csrf_token_is_rejected(): void
{
    [$p] = setup_role('owner');
    $res = http('POST', '/dashboard/settings', ['_token' => 'wrong', 'city' => 'Hacked', 'country' => 'Sri Lanka']);
    assert_status(419, $res);
    assert_eq('Ella', val('SELECT city FROM properties WHERE id = ?', [$p['id']]));
}

function test_admin_creates_owner_with_invite(): void
{
    $p = make_property(['name' => 'Invite Villa']);
    act_as(make_user(['is_super_admin' => 1]));
    $res = http('POST', '/admin/properties/' . $p['id'] . '/owner', ['name' => 'Olivia Owner', 'email' => 'olivia@example.com']);
    assert_status(302, $res);
    $u = row('SELECT * FROM users WHERE email = ?', ['olivia@example.com']);
    assert_eq(null, $u['password_hash'], 'no password until invite accepted');
    assert_eq('owner', val('SELECT role FROM property_users WHERE user_id = ? AND property_id = ?', [$u['id'], $p['id']]));
    assert_contains('Invite Villa', $GLOBALS['__mail'][0]['subject']);
}
