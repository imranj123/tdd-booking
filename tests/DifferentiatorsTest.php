<?php
declare(strict_types=1);

// Phase 7: extras after booking, channel manager groundwork, online check-in.

function dif_fixture(string $slug = 'dif-stay', string $code = 'DIF'): array
{
    $p = make_property(['slug' => $slug, 'name' => 'DF ' . $slug, 'code' => $code]);
    $rt = make_room_type($p, 'Lake Room');
    q("UPDATE room_types SET base_rate = '100.00', max_adults = 4 WHERE id = ?", [$rt]);
    make_unit($p, $rt, 'Lake 1');
    make_unit($p, $rt, 'Lake 2');
    return [row('SELECT * FROM properties WHERE id = ?', [$p['id']]), $rt];
}

function dif_day(int $n): string { return date('Y-m-d', strtotime("+$n days")); }

function dif_booking(array $p, int $rt, int $from = 10, int $nights = 2): array
{
    [$search] = validate_search($p, ['check_in' => dif_day($from), 'check_out' => dif_day($from + $nights), 'adults' => '2', 'children' => '0']);
    return create_manual_booking($p, $search, [$rt => 1], ['name' => 'Nimal Silva', 'email' => 'nimal@example.com', 'phone' => '0771234567']);
}

function dif_addon(array $p, array $o = []): int
{
    return insert('addons', $o + ['property_id' => $p['id'], 'name' => 'Airport pickup', 'price' => '30.00', 'pricing_type' => 'per_booking', 'max_quantity' => 1,
        'lead_hours' => 0, 'min_nights' => 0, 'taxable' => 0, 'is_active' => 1, 'offer_after_booking' => 1, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
}

/* ---------- extras after booking ---------- */

function test_upsell_hidden_until_flag_on(): void
{
    [$p, $rt] = dif_fixture();
    dif_addon($p);
    $b = dif_booking($p, $rt);
    assert_eq([], upsell_offers($p, $b));
    [$id, $err] = request_addon_order($p, $b, (int)val('SELECT id FROM addons'), []);
    assert_eq(null, $id);
    assert_true($err !== null);
    assert_not_contains('Add extras to your stay', http('GET', '/dif-stay/manage/' . $b['manage_token'])['body']);
}

function test_guest_asks_then_staff_adds_extra_at_guest_price(): void
{
    [$p, $rt] = dif_fixture();
    save_feature('addon_upsell', 'on', []);
    $aid = dif_addon($p);
    $b = dif_booking($p, $rt);
    assert_eq('200.00', $b['total']);
    $url = '/dif-stay/manage/' . $b['manage_token'];
    assert_contains('Add extras to your stay', http('GET', $url)['body']);
    http('POST', $url, ['action' => 'extra', 'addon_id' => (string)$aid]);
    $o = row('SELECT * FROM addon_orders');
    assert_eq('requested', $o['status']);
    assert_eq('30.00', $o['total']);
    assert_eq('200.00', reload_booking($b)['total'], 'nothing changes until staff accept');
    assert_eq([], upsell_offers($p, reload_booking($b)), 'not offered twice');
    q("UPDATE addons SET price = '50.00' WHERE id = ?", [$aid]);
    act_as(owner_of($p), $p);
    http('POST', '/dashboard/bookings/' . $b['id'], ['do' => 'order_accept', 'order' => (string)$o['id']]);
    assert_eq('accepted', val('SELECT status FROM addon_orders WHERE id = ?', [$o['id']]));
    assert_eq('230.00', reload_booking($b)['total'], 'price the guest saw');
    $r = upsell_results((int)$p['id'])[$aid];
    assert_eq(1, $r['asked']);
    assert_eq(1, $r['added']);
    assert_eq(0, $r['with_booking']);
}

function test_extra_rules_min_nights_lead_time_and_ota(): void
{
    [$p, $rt] = dif_fixture();
    save_feature('addon_upsell', 'on', []);
    dif_addon($p, ['name' => 'Long stay dinner', 'min_nights' => 5]);
    dif_addon($p, ['name' => 'Off', 'offer_after_booking' => 0]);
    dif_addon($p, ['name' => 'Short notice', 'lead_hours' => 2000]);
    $b = dif_booking($p, $rt);
    assert_eq([], upsell_offers($p, $b), 'none qualify');
    $long = dif_booking($p, $rt, 30, 6);
    assert_eq(['Long stay dinner'], array_column(upsell_offers($p, $long), 'name'));
    q("UPDATE bookings SET source = 'ota' WHERE id = ?", [$long['id']]);
    assert_eq([], upsell_offers($p, reload_booking($long)), 'never on OTA bookings');
}

function test_extra_orders_are_property_separated(): void
{
    [$a, $rta] = dif_fixture('dif-a', 'DFA');
    [$bp, $rtb] = dif_fixture('dif-b', 'DFB');
    save_feature('addon_upsell', 'on', []);
    $aidB = dif_addon($bp);
    dif_addon($a);
    $ba = dif_booking($a, $rta);
    $bb = dif_booking($bp, $rtb);
    [$none] = request_addon_order($a, $ba, $aidB, []);
    assert_eq(null, $none, "A's booking can't order B's extra");
    [$oid] = request_addon_order($bp, $bb, $aidB, []);
    act_as(owner_of($a), $a);
    http('POST', '/dashboard/bookings/' . $ba['id'], ['do' => 'order_accept', 'order' => (string)$oid]);
    assert_eq('requested', val('SELECT status FROM addon_orders WHERE id = ?', [$oid]), "A's owner can't answer B's request");
    assert_eq('200.00', reload_booking($bb)['total']);
}

/* ---------- channel manager groundwork ---------- */

function test_channel_changes_recorded_only_for_mapped_rooms_and_merged(): void
{
    [$p, $rt] = dif_fixture();
    save_feature('channel_manager', 'on', []);
    dif_booking($p, $rt);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM channel_outbox'), 'no mapping, nothing noted');
    insert('channel_mappings', ['property_id' => $p['id'], 'provider' => 'channex', 'room_type_id' => $rt, 'external_room_id' => 'R-1', 'created_at' => now()]);
    dif_booking($p, $rt, 10, 2);
    dif_booking($p, $rt, 20, 3);
    $rows = rows('SELECT * FROM channel_outbox');
    assert_eq(1, count($rows), 'merged into one pending range');
    assert_eq(dif_day(10), $rows[0]['date_from']);
    assert_eq(dif_day(23), $rows[0]['date_to']);
    assert_eq('pending', $rows[0]['status']);
}

function test_channel_outbox_off_by_flag_and_pruned(): void
{
    [$p, $rt] = dif_fixture();
    insert('channel_mappings', ['property_id' => $p['id'], 'provider' => 'channex', 'room_type_id' => $rt, 'external_room_id' => 'R-1', 'created_at' => now()]);
    dif_booking($p, $rt);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM channel_outbox'), 'flag off');
    save_feature('channel_manager', 'on', []);
    channel_note_change((int)$p['id'], 'rates', dif_day(1), dif_day(5));
    q('UPDATE channel_outbox SET updated_at = ?', [date('Y-m-d H:i:s', time() - 31 * 86400)]);
    assert_eq(1, prune_channel_outbox());
}

function test_channel_mapping_page_is_property_separated(): void
{
    [$a, $rta] = dif_fixture('dif-a', 'DFA');
    [$bp, $rtb] = dif_fixture('dif-b', 'DFB');
    act_as(owner_of($a), $a);
    assert_status(404, http('GET', '/dashboard/channels/manager'), 'flag off');
    save_feature('channel_manager', 'on', []);
    assert_status(200, http('GET', '/dashboard/channels/manager'));
    http('POST', '/dashboard/channels/manager', ['provider' => 'channex', 'room' => [(string)$rta => 'A-ROOM', (string)$rtb => 'B-ROOM']]);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM channel_mappings'));
    assert_eq((int)$a['id'], (int)val('SELECT property_id FROM channel_mappings'));
    $desk = make_user();
    add_member($a, $desk, 'front_desk');
    act_as($desk, $a);
    http('POST', '/dashboard/channels/manager', ['provider' => 'channex', 'room' => [(string)$rta => '']]);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM channel_mappings'), 'front desk cannot change mappings');
}

/* ---------- online check-in ---------- */

function test_online_checkin_saves_names_and_time(): void
{
    [$p, $rt] = dif_fixture();
    $b = dif_booking($p, $rt);
    $url = '/dif-stay/manage/' . $b['manage_token'];
    assert_not_contains('Check in online', http('GET', $url)['body'], 'flag off');
    save_feature('digital_checkin', 'on', []);
    assert_contains('Check in online', http('GET', $url)['body']);
    http('POST', $url, ['action' => 'checkin', 'arrival_time' => '15:30', 'names' => ['Nimal Silva', 'Sita Silva'], 'note' => 'Late lunch']);
    $reg = booking_registration($b);
    assert_eq('15:30:00', $reg['arrival_time']);
    assert_eq(['Nimal Silva', 'Sita Silva'], array_column($reg['guests'], 'full_name'));
    http('POST', $url, ['action' => 'checkin', 'arrival_time' => '18:00', 'names' => ['Nimal Silva', '']]);
    $reg = booking_registration($b);
    assert_eq('18:00:00', $reg['arrival_time'], 'updated, not duplicated');
    assert_eq(1, count($reg['guests']));
    assert_eq(1, (int)val('SELECT COUNT(*) FROM guest_registrations'));
}

function test_online_checkin_rejects_bad_input_and_closed_bookings(): void
{
    [$p, $rt] = dif_fixture();
    save_feature('digital_checkin', 'on', []);
    $b = dif_booking($p, $rt);
    assert_true(isset(save_registration($p, $b, ['arrival_time' => '25:00', 'names' => ['Nimal']])['arrival_time']));
    assert_true(isset(save_registration($p, $b, ['arrival_time' => '14:00', 'names' => ['']])['names']));
    cancel_booking($b, 'property', 'test');
    assert_true(isset(save_registration($p, reload_booking($b), ['arrival_time' => '14:00', 'names' => ['Nimal']])['arrival_time']), 'closed after cancel');
    assert_eq(0, (int)val('SELECT COUNT(*) FROM guest_registrations'));
}

function test_checkin_names_deleted_after_stay_and_separated(): void
{
    [$a, $rta] = dif_fixture('dif-a', 'DFA');
    [$bp, $rtb] = dif_fixture('dif-b', 'DFB');
    save_feature('digital_checkin', 'on', []);
    $ba = dif_booking($a, $rta);
    $bb = dif_booking($bp, $rtb);
    assert_eq([], save_registration($bp, $bb, ['arrival_time' => '14:00', 'names' => ['Guest B']]));
    act_as(owner_of($a), $a);
    assert_not_contains('Guest B', http('GET', '/dashboard/bookings/' . $ba['id'])['body']);
    assert_status(404, http('GET', '/dashboard/bookings/' . $bb['id']));
    assert_eq([], save_registration($a, $ba, ['arrival_time' => '14:00', 'names' => ['Guest A']]));
    assert_contains('Guest A', http('GET', '/dashboard/bookings/' . $ba['id'])['body']);
    q('UPDATE bookings SET check_in = ?, check_out = ? WHERE id = ?', [date('Y-m-d', strtotime('-40 days')), date('Y-m-d', strtotime('-38 days')), $bb['id']]);
    assert_eq(1, purge_old_registrations());
    assert_eq(0, (int)val('SELECT COUNT(*) FROM registration_guests WHERE property_id = ?', [$bp['id']]));
    assert_eq(1, (int)val('SELECT COUNT(*) FROM registration_guests WHERE property_id = ?', [$a['id']]));
}
