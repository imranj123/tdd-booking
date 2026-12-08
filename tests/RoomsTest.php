<?php
declare(strict_types=1);

function room_post(array $o = []): array
{
    return array_merge(['do' => 'save', 'name' => 'Deluxe Double', 'slug' => '', 'description' => '', 'max_adults' => '2', 'max_children' => '1', 'max_occupancy' => '3',
        'bed_config' => '1 king', 'size_sqm' => '30', 'base_rate' => '20000', 'extra_adult_rate' => '', 'extra_child_rate' => ''], $o);
}

function test_owner_creates_room_type_with_auto_slug_and_log(): void
{
    $p = make_property();
    act_as(owner_of($p), $p);
    $res = http('POST', '/dashboard/rooms/new', room_post());
    assert_status(302, $res);
    $rt = row('SELECT * FROM room_types WHERE property_id = ?', [$p['id']]);
    assert_eq('deluxe-double', $rt['slug']);
    assert_eq('20000.00', $rt['base_rate']);
    assert_eq('/dashboard/rooms/' . $rt['id'], $res['location']);
    assert_eq(1, (int)val("SELECT COUNT(*) FROM activity_logs WHERE action = 'room_type.created'"));
}

function test_room_type_validation(): void
{
    $p = make_property();
    act_as(owner_of($p), $p);
    $res = http('POST', '/dashboard/rooms/new', room_post(['max_adults' => '4', 'max_occupancy' => '3']));
    assert_status(200, $res);
    assert_contains('at least the max adults', $res['body']);
    $res = http('POST', '/dashboard/rooms/new', room_post(['base_rate' => '0']));
    assert_status(200, $res);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM room_types WHERE property_id = ?', [$p['id']]));
}

function test_base_rate_change_is_logged_as_rate_change(): void
{
    $p = make_property();
    $rt = make_room_type($p, 'Suite');
    act_as(owner_of($p), $p);
    assert_status(302, http('POST', "/dashboard/rooms/$rt", room_post(['name' => 'Suite', 'slug' => 'suite', 'base_rate' => '12345.5'])));
    assert_eq('12345.50', val('SELECT base_rate FROM room_types WHERE id = ?', [$rt]));
    $log = row("SELECT * FROM activity_logs WHERE action = 'rates.base_changed'");
    assert_contains('12345.50', (string)$log['meta']);
}

function test_cannot_archive_room_type_with_future_confirmed_booking(): void
{
    $p = make_property();
    $rt = make_room_type($p, 'Suite');
    $u = make_unit($p, $rt);
    make_booking($p, $rt, $u, date('Y-m-d', strtotime('+10 days')), date('Y-m-d', strtotime('+12 days')));
    act_as(owner_of($p), $p);
    http('POST', "/dashboard/rooms/$rt", ['do' => 'archive']);
    assert_eq(1, (int)val('SELECT is_active FROM room_types WHERE id = ?', [$rt]), 'still active');
    assert_contains('1 upcoming confirmed booking', http('GET', "/dashboard/rooms/$rt")['body']);

    $rt2 = make_room_type($p, 'Old');
    $u2 = make_unit($p, $rt2);
    make_booking($p, $rt2, $u2, date('Y-m-d', strtotime('-10 days')), date('Y-m-d', strtotime('-8 days')));
    http('POST', "/dashboard/rooms/$rt2", ['do' => 'archive']);
    assert_eq(0, (int)val('SELECT is_active FROM room_types WHERE id = ?', [$rt2]), 'past bookings don\'t stop archiving');
    assert_not_contains('>Old<', http('GET', '/dashboard/rooms')['body']);
    http('POST', "/dashboard/rooms/$rt2", ['do' => 'restore']);
    assert_eq(1, (int)val('SELECT is_active FROM room_types WHERE id = ?', [$rt2]));
}

function test_units_add_and_unique_names(): void
{
    $p = make_property();
    $rt = make_room_type($p, 'Suite');
    act_as(owner_of($p), $p);
    assert_status(302, http('POST', "/dashboard/rooms/$rt", ['do' => 'unit_add', 'name' => 'Suite 1', 'status' => 'active']));
    $res = http('POST', "/dashboard/rooms/$rt", ['do' => 'unit_add', 'name' => 'Suite 1', 'status' => 'active']);
    assert_status(200, $res);
    assert_contains('already called', $res['body']);
    assert_eq(1, active_unit_count((int)$p['id'], $rt));
    assert_contains('1 active unit', http('GET', '/dashboard/rooms')['body']);
}

function test_plan_unit_limit_is_enforced(): void
{
    $plan = insert('plans', ['name' => 'Tiny', 'billing_type' => 'monthly', 'max_units' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $p = make_property(['plan_id' => $plan]);
    $rt = make_room_type($p, 'Suite');
    make_unit($p, $rt, 'Suite 1');
    act_as(owner_of($p), $p);
    assert_contains('Your plan allows 1 units', http('POST', "/dashboard/rooms/$rt", ['do' => 'unit_add', 'name' => 'Suite 2', 'status' => 'active'])['body']);
}

function test_unit_to_maintenance_with_future_booking_needs_confirmation(): void
{
    $p = make_property();
    $rt = make_room_type($p, 'Suite');
    $u = make_unit($p, $rt, 'Suite 1');
    make_booking($p, $rt, $u, date('Y-m-d', strtotime('+3 days')), date('Y-m-d', strtotime('+5 days')));
    act_as(owner_of($p), $p);
    $res = http('POST', "/dashboard/rooms/$rt", ['do' => 'unit_save', 'unit_id' => (string)$u, 'name' => 'Suite 1', 'status' => 'maintenance']);
    assert_status(200, $res);
    assert_contains('1 upcoming booking', $res['body']);
    assert_eq('active', val('SELECT status FROM units WHERE id = ?', [$u]), 'not changed yet');
    http('POST', "/dashboard/rooms/$rt", ['do' => 'unit_save', 'unit_id' => (string)$u, 'name' => 'Suite 1', 'status' => 'maintenance', 'confirm' => '1']);
    assert_eq('maintenance', val('SELECT status FROM units WHERE id = ?', [$u]));
    assert_eq(0, active_unit_count((int)$p['id'], $rt));
}

function test_amenities_save_only_known_ids(): void
{
    seed_amenities();
    $p = make_property();
    $rt = make_room_type($p, 'Suite');
    $wifi = (int)val("SELECT id FROM amenities WHERE name = 'Wi-Fi'");
    $pool = (int)val("SELECT id FROM amenities WHERE name = 'Swimming pool'");
    act_as(owner_of($p), $p);
    http('POST', "/dashboard/rooms/$rt", ['do' => 'amenities', 'amenities' => [(string)$wifi, (string)$pool, '999999']]);
    $ids = room_type_amenity_ids((int)$p['id'], $rt);
    sort($ids);
    assert_eq([$wifi, $pool], $ids);
    assert_true((int)val('SELECT COUNT(*) FROM amenities') >= 30, 'about 30 amenities seeded');
}

function test_reorder_room_types(): void
{
    $p = make_property();
    $a = make_room_type($p, 'A');
    $b = make_room_type($p, 'B');
    $c = make_room_type($p, 'C');
    act_as(owner_of($p), $p);
    http('POST', '/dashboard/rooms', ['do' => 'reorder', 'order' => [(string)$c, (string)$a, (string)$b]]);
    assert_eq([$c, $a, $b], array_map('intval', array_column(rows('SELECT id FROM room_types WHERE property_id = ? ORDER BY sort_order', [$p['id']]), 'id')));
    http('POST', '/dashboard/rooms', ['do' => 'reorder', 'id' => (string)$b, 'dir' => 'up']);
    assert_eq([$c, $b, $a], array_map('intval', array_column(rows('SELECT id FROM room_types WHERE property_id = ? ORDER BY sort_order', [$p['id']]), 'id')));
}

function test_rooms_are_isolated_between_properties(): void
{
    $a = make_property();
    $b = make_property();
    $rtA = make_room_type($a, 'Alpha Room');
    $rtB = make_room_type($b, 'Bravo Room');
    $unitB = make_unit($b, $rtB, 'Bravo 1');
    act_as(owner_of($a), $a);
    assert_status(404, http('GET', "/dashboard/rooms/$rtB"));
    assert_status(404, http('POST', "/dashboard/rooms/$rtB", room_post()));
    assert_status(404, http('POST', "/dashboard/rooms/$rtA", ['do' => 'unit_save', 'unit_id' => (string)$unitB, 'name' => 'Hacked', 'status' => 'inactive']));
    http('POST', '/dashboard/rooms', ['do' => 'reorder', 'order' => [(string)$rtB]]);
    assert_eq('Bravo 1', val('SELECT name FROM units WHERE id = ?', [$unitB]));
    assert_eq('active', val('SELECT status FROM units WHERE id = ?', [$unitB]));
    assert_not_contains('Bravo Room', http('GET', '/dashboard/rooms')['body']);
}

function test_front_desk_can_view_rooms_but_not_edit(): void
{
    $p = make_property();
    $rt = make_room_type($p, 'Suite');
    $u = make_user();
    add_member($p, $u, 'front_desk');
    act_as($u, $p);
    assert_status(200, http('GET', '/dashboard/rooms'));
    assert_status(200, http('GET', "/dashboard/rooms/$rt"));
    assert_status(403, http('GET', '/dashboard/rooms/new'));
    assert_status(403, http('POST', "/dashboard/rooms/$rt", room_post()));
    assert_status(403, http('POST', '/dashboard/rooms/gallery', ['do' => 'photo_delete', 'photo_id' => '1']));
}

function test_photos_are_resized_and_served_only_for_their_property(): void
{
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagejpeg')) { echo "    (skipped: no GD)\n"; return; }
    $p = make_property();
    $other = make_property();
    $rt = make_room_type($p, 'Suite');
    $src = tempnam(sys_get_temp_dir(), 'img');
    $img = imagecreatetruecolor(2400, 1200);
    imagejpeg($img, $src, 90);
    imagedestroy($img);
    $stored = store_photo((int)$p['id'], $src);
    @unlink($src);
    [$lw] = getimagesize(storage_path() . '/' . $stored['path']);
    [$tw] = getimagesize(storage_path() . '/' . $stored['thumb_path']);
    assert_eq(1600, $lw);
    assert_eq(400, $tw);
    insert('room_type_photos', ['property_id' => $p['id'], 'room_type_id' => $rt] + $stored + ['sort_order' => 0, 'created_at' => now()]);
    $url = photo_url((int)$p['id'], $stored['path']);
    $res = http('GET', $url);
    assert_status(200, $res);
    assert_true(in_array($res['headers']['Content-Type'], ['image/webp', 'image/jpeg'], true));
    assert_status(404, http('GET', str_replace('/photos/' . $p['id'] . '/', '/photos/' . $other['id'] . '/', $url)), 'other property path');
    assert_eq(null, photo_url((int)$other['id'], $stored['path']));
    delete_photo_files($stored);
}
