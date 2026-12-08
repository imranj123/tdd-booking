<?php
declare(strict_types=1);

// A user of property A must never see or change property B — through the dashboard or the scoped data layer.

function test_owner_sees_only_their_own_property_on_dashboard(): void
{
    $a = make_property(['name' => 'Alpha Villa']);
    $b = make_property(['name' => 'Bravo Hotel']);
    $u = make_user();
    add_member($a, $u, 'owner');
    act_as($u);
    $res = http('GET', '/dashboard');
    assert_status(200, $res);
    assert_contains('Alpha Villa', $res['body']);
    assert_not_contains('Bravo Hotel', $res['body']);
}

function test_tampered_session_property_is_ignored(): void
{
    $a = make_property(['name' => 'Alpha Villa']);
    $b = make_property(['name' => 'Bravo Hotel']);
    $u = make_user();
    add_member($a, $u, 'owner');
    act_as($u, $b); // session says B, but the user only belongs to A
    $res = http('GET', '/dashboard');
    assert_status(200, $res);
    assert_contains('Alpha Villa', $res['body']);
    assert_not_contains('Bravo Hotel', $res['body']);
    assert_eq((int)$a['id'], $_SESSION['property_id'], 'session reset to own property');
}

function test_cannot_switch_into_another_property(): void
{
    $a = make_property();
    $b = make_property(['name' => 'Bravo Hotel']);
    $u = make_user();
    add_member($a, $u, 'owner');
    act_as($u, $a);
    $res = http('POST', '/dashboard/switch', ['property_id' => (string)$b['id']]);
    assert_status(403, $res);
    assert_eq((int)$a['id'], $_SESSION['property_id']);
}

function test_switch_works_between_own_properties(): void
{
    $a = make_property();
    $b = make_property(['name' => 'Second Place']);
    $u = make_user();
    add_member($a, $u, 'owner');
    add_member($b, $u, 'manager');
    act_as($u);
    assert_eq('/dashboard/choose', http('GET', '/dashboard')['location'], 'two properties → choose first');
    $res = http('POST', '/dashboard/switch', ['property_id' => (string)$b['id']]);
    assert_eq('/dashboard', $res['location']);
    assert_contains('Second Place', http('GET', '/dashboard')['body']);
}

function test_settings_post_only_changes_own_property(): void
{
    $a = make_property(['name' => 'Alpha Villa', 'city' => 'Ella']);
    $b = make_property(['name' => 'Bravo Hotel', 'city' => 'Kandy']);
    $u = make_user();
    add_member($a, $u, 'owner');
    act_as($u, $a);
    $res = http('POST', '/dashboard/settings', ['property_id' => (string)$b['id'], 'id' => (string)$b['id'], 'city' => 'Hacked', 'country' => 'Sri Lanka']);
    assert_status(302, $res);
    assert_eq('Kandy', val('SELECT city FROM properties WHERE id = ?', [$b['id']]), 'B untouched');
    assert_eq('Hacked', val('SELECT city FROM properties WHERE id = ?', [$a['id']]), 'A updated');
}

function test_cannot_change_or_remove_a_team_member_of_another_property(): void
{
    $a = make_property();
    $b = make_property();
    $ownerA = make_user();
    $ownerB = make_user();
    add_member($a, $ownerA, 'owner');
    $mB = add_member($b, $ownerB, 'owner');
    act_as($ownerA, $a);
    assert_status(404, http('POST', '/dashboard/team', ['do' => 'remove', 'membership_id' => (string)$mB]));
    assert_status(404, http('POST', '/dashboard/team', ['do' => 'role', 'membership_id' => (string)$mB, 'role' => 'front_desk']));
    assert_eq('owner', val('SELECT role FROM property_users WHERE id = ?', [$mB]), 'B membership untouched');
}

function test_removed_member_loses_access_immediately(): void
{
    $a = make_property();
    $u = make_user();
    $m = add_member($a, $u, 'manager');
    act_as($u, $a);
    assert_status(200, http('GET', '/dashboard'));
    q('DELETE FROM property_users WHERE id = ?', [$m]);
    assert_status(403, http('GET', '/dashboard'));
}

function test_property_user_cannot_open_super_admin(): void
{
    $a = make_property();
    $u = make_user();
    add_member($a, $u, 'owner');
    act_as($u, $a);
    assert_status(403, http('GET', '/admin'));
    assert_status(403, http('GET', '/admin/properties/' . $a['id']));
    assert_status(403, http('POST', '/admin/properties/' . $a['id'] . '/open'));
}

function test_guest_is_sent_to_login(): void
{
    $res = http('GET', '/dashboard/settings');
    assert_status(302, $res);
    assert_eq('/login?next=%2Fdashboard%2Fsettings', $res['location']);
}

function test_scoped_queries_never_return_other_property_rows(): void
{
    $a = make_property();
    $b = make_property();
    $rtA = make_room_type($a, 'Alpha Room');
    $rtB = make_room_type($b, 'Bravo Room');
    $GLOBALS['__ctx'] = ['property' => $a];
    assert_true(scoped_find('room_types', $rtA) !== null, 'own row found');
    assert_eq(null, scoped_find('room_types', $rtB), 'other property row hidden');
    assert_eq(0, scoped_update('room_types', $rtB, ['name' => 'Hacked']), 'update blocked');
    assert_eq(0, scoped_delete('room_types', $rtB), 'delete blocked');
    assert_eq(['Alpha Room'], array_column(scoped_rows('room_types'), 'name'));
    $newId = scoped_insert('room_types', ['property_id' => $b['id'], 'name' => 'Sneaky', 'slug' => 'sneaky', 'base_rate' => '1.00']);
    assert_eq((int)$a['id'], (int)val('SELECT property_id FROM room_types WHERE id = ?', [$newId]), 'insert forced to own property');
    assert_eq('Bravo Room', val('SELECT name FROM room_types WHERE id = ?', [$rtB]));
}

function test_scoped_helpers_refuse_without_tenant_or_on_global_tables(): void
{
    $GLOBALS['__ctx'] = [];
    assert_throws(fn() => scoped_rows('room_types'), 'no tenant → exception');
    $GLOBALS['__ctx'] = ['property' => make_property()];
    assert_throws(fn() => scoped_rows('users'), 'users is not a tenant table');
}

function test_database_rejects_cross_property_links(): void
{
    // Composite foreign keys: a unit of property A can't point at a room type of property B.
    $a = make_property();
    $b = make_property();
    $rtB = make_room_type($b);
    assert_throws(fn() => insert('units', ['property_id' => $a['id'], 'room_type_id' => $rtB, 'name' => 'X', 'created_at' => now(), 'updated_at' => now()]),
        'DB should reject a unit linked to another property\'s room type');
}

function test_super_admin_can_open_any_property_dashboard(): void
{
    $a = make_property(['name' => 'Alpha Villa']);
    $admin = make_user(['is_super_admin' => 1]);
    act_as($admin);
    $res = http('POST', '/admin/properties/' . $a['id'] . '/open');
    assert_eq('/dashboard', $res['location']);
    $res = http('GET', '/dashboard');
    assert_status(200, $res);
    assert_contains('Alpha Villa', $res['body']);
    assert_contains('as super admin', $res['body']);
}
