<?php
declare(strict_types=1);

// Phase 5: booking changes, guest change requests, housekeeping, support tickets.

function dop_fixture(string $slug = 'op-stay', string $code = 'OPS'): array
{
    $p = make_property(['slug' => $slug, 'name' => 'OP ' . $slug, 'code' => $code]);
    $rt = make_room_type($p, 'Garden Room');
    q("UPDATE room_types SET base_rate = '100.00', max_adults = 4 WHERE id = ?", [$rt]);
    $u1 = make_unit($p, $rt, 'Garden 1');
    $u2 = make_unit($p, $rt, 'Garden 2');
    return [row('SELECT * FROM properties WHERE id = ?', [$p['id']]), $rt, $u1, $u2];
}

function dop_day(int $n): string { return date('Y-m-d', strtotime("+$n days")); }

// A real confirmed booking made through the normal path (hold → confirm), so prices and rooms are genuine.
function dop_booking(array $p, int $rt, int $from = 10, int $nights = 2): array
{
    [$search] = validate_search($p, ['check_in' => dop_day($from), 'check_out' => dop_day($from + $nights), 'adults' => '2', 'children' => '0']);
    return create_manual_booking($p, $search, [$rt => 1], ['name' => 'Kamal Perera', 'email' => 'kamal@example.com', 'phone' => '0771234567']);
}

function dop_stay(array $b, int $from, int $nights, int $adults = 2, ?array $sel = null): array
{
    return ['check_in' => dop_day($from), 'check_out' => dop_day($from + $nights), 'nights' => $nights, 'adults' => $adults, 'children' => 0, 'selection' => $sel ?? booking_selection($b)];
}

function dop_nights(array $b): array
{
    return array_column(rows("SELECT date FROM availability_blocks WHERE booking_id = ? AND reason = 'booked' ORDER BY date", [$b['id']]), 'date');
}

/* ---------- staff changes ---------- */

function test_staff_change_moves_nights_and_reprices(): void
{
    [$p, $rt] = dop_fixture();
    $b = dop_booking($p, $rt);
    assert_eq('200.00', $b['total']);
    [$new, $err] = apply_booking_change($p, $b, dop_stay($b, 20, 3), ['by' => 'staff', 'user_id' => null]);
    assert_eq(null, $err);
    assert_eq('300.00', $new['total']);
    assert_eq(dop_day(20), $new['check_in']);
    assert_eq([dop_day(20), dop_day(21), dop_day(22)], dop_nights($new));
    assert_eq(1, (int)val('SELECT COUNT(*) FROM booking_revisions WHERE booking_id = ?', [$b['id']]));
    assert_eq('confirmed', $new['status']);
}

function test_change_that_cannot_be_secured_keeps_the_old_nights(): void
{
    [$p, $rt, $u1, $u2] = dop_fixture();
    $b = dop_booking($p, $rt);
    $before = dop_nights($b);
    // Both rooms taken on the new dates.
    make_booking($p, $rt, $u1, dop_day(30), dop_day(32));
    make_booking($p, $rt, $u2, dop_day(30), dop_day(32));
    [$new, $err] = apply_booking_change($p, $b, dop_stay($b, 30, 2), ['by' => 'staff']);
    assert_eq(null, $new);
    assert_contains('not free', $err);
    $b2 = reload_booking($b);
    assert_eq($b['check_in'], $b2['check_in']);
    assert_eq($before, dop_nights($b2), 'old nights still held');
    assert_eq(0, (int)val('SELECT COUNT(*) FROM booking_revisions'));
}

function test_change_keeps_the_same_unit_when_free(): void
{
    [$p, $rt] = dop_fixture();
    $b = dop_booking($p, $rt);
    $unit = (int)val('SELECT unit_id FROM booking_rooms WHERE booking_id = ?', [$b['id']]);
    // Extending by a night that overlaps the current stay works: its own nights don't block it.
    [$new] = apply_booking_change($p, $b, dop_stay($b, 10, 3), ['by' => 'staff']);
    assert_eq($unit, (int)val('SELECT unit_id FROM booking_rooms WHERE booking_id = ?', [$new['id']]));
    assert_eq('300.00', $new['total']);
}

function test_agreed_price_and_preview_change_nothing_until_saved(): void
{
    [$p, $rt] = dop_fixture();
    $b = dop_booking($p, $rt);
    [$pv, $err] = booking_change_preview($p, $b, dop_stay($b, 15, 4), true);
    assert_eq('400.00', $pv['new_total']);
    assert_eq('200.00', $pv['difference']);
    assert_eq($b['check_in'], reload_booking($b)['check_in'], 'preview saves nothing');
    assert_eq(2, count(dop_nights($b)));
    [$new] = apply_booking_change($p, $b, dop_stay($b, 15, 4), ['by' => 'staff', 'total' => '350', 'reason' => 'Long-stay deal']);
    assert_eq('350.00', $new['total']);
    assert_eq('Long-stay deal', $new['override_reason']);
    assert_eq('400.00', json_decode($new['price_breakdown'], true)['engine_total']);
}

function test_ota_cancelled_and_bad_dates_are_refused(): void
{
    [$p, $rt, $u1] = dop_fixture();
    $b = dop_booking($p, $rt);
    [, $e] = booking_change_input($p, $b, ['check_in' => dop_day(5), 'check_out' => dop_day(4), 'adults' => '2'], true);
    assert_true(isset($e['check_out']));
    [, $e] = booking_change_input($p, $b, ['check_in' => dop_day(-3), 'check_out' => dop_day(2), 'adults' => '2'], true);
    assert_true(isset($e['check_in']), 'no past check-in');
    $ota = reload_booking(['id' => make_booking($p, $rt, $u1, dop_day(40), dop_day(41)), 'property_id' => $p['id']]);
    q("UPDATE bookings SET source = 'ota' WHERE id = ?", [$ota['id']]);
    assert_true(booking_change_problem(reload_booking($ota)) !== null);
    $c = cancel_booking($b, 'property', 'test');
    [$new, $err] = apply_booking_change($p, $c, dop_stay($c, 20, 2), ['by' => 'staff']);
    assert_eq(null, $new);
}

function test_change_page_needs_flag_and_is_tenant_isolated(): void
{
    [$a, $rt] = dop_fixture('op-a', 'OPA');
    [$bp, $rtb] = dop_fixture('op-b', 'OPB');
    $ba = dop_booking($a, $rt);
    $bb = dop_booking($bp, $rtb);
    act_as(owner_of($a), $a);
    assert_status(404, http('GET', '/dashboard/bookings/' . $ba['id'] . '/change'), 'flag off');
    save_feature('booking_changes', 'on', []);
    assert_status(200, http('GET', '/dashboard/bookings/' . $ba['id'] . '/change'));
    assert_status(404, http('GET', '/dashboard/bookings/' . $bb['id'] . '/change'));
    http('POST', '/dashboard/bookings/' . $bb['id'] . '/change', ['do' => 'save', 'check_in' => dop_day(20), 'check_out' => dop_day(22), 'adults' => '2', 'children' => '0', 'qty' => [(string)$rtb => '1']]);
    assert_eq($bb['check_in'], reload_booking($bb)['check_in'], 'other property untouched');
    $res = http('POST', '/dashboard/bookings/' . $ba['id'] . '/change', ['do' => 'save', 'check_in' => dop_day(20), 'check_out' => dop_day(22), 'adults' => '2', 'children' => '0', 'qty' => [(string)$rt => '1'], 'notify' => '1']);
    assert_status(302, $res);
    assert_eq(dop_day(20), reload_booking($ba)['check_in']);
    assert_eq(1, (int)val("SELECT COUNT(*) FROM email_log WHERE template = 'guest_changed'"));
}

function test_front_desk_cannot_set_an_agreed_price(): void
{
    [$p, $rt] = dop_fixture();
    save_feature('booking_changes', 'on', []);
    $b = dop_booking($p, $rt);
    $desk = make_user();
    add_member($p, $desk, 'front_desk');
    act_as($desk, $p);
    $res = http('POST', '/dashboard/bookings/' . $b['id'] . '/change', ['do' => 'save', 'check_in' => dop_day(20), 'check_out' => dop_day(22), 'adults' => '2', 'children' => '0', 'qty' => [(string)$rt => '1'], 'total' => '1', 'reason' => 'friend']);
    assert_contains('Only owners and managers', $res['body']);
    assert_eq('200.00', reload_booking($b)['total']);
}

/* ---------- guest requests ---------- */

function test_guest_request_then_owner_approves(): void
{
    [$p, $rt] = dop_fixture();
    save_feature('guest_change_requests', 'on', []);
    $b = dop_booking($p, $rt);
    $url = '/op-stay/manage/' . $b['manage_token'];
    assert_contains('Ask to change dates', http('GET', $url)['body']);
    http('POST', $url, ['action' => 'change', 'check_in' => dop_day(12), 'check_out' => dop_day(15), 'adults' => '2', 'children' => '0', 'message' => 'Flight moved']);
    $req = row('SELECT * FROM booking_change_requests');
    assert_eq('pending', $req['status']);
    assert_eq('300.00', $req['quoted_total']);
    assert_eq($b['check_in'], reload_booking($b)['check_in'], 'nothing changes yet');
    http('POST', $url, ['action' => 'change', 'check_in' => dop_day(13), 'check_out' => dop_day(15), 'adults' => '2', 'children' => '0']);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM booking_change_requests'), 'one open request at a time');
    act_as(owner_of($p), $p);
    http('POST', '/dashboard/bookings/' . $b['id'], ['do' => 'request_approve', 'request' => (string)$req['id']]);
    $b2 = reload_booking($b);
    assert_eq(dop_day(12), $b2['check_in']);
    assert_eq('approved', val('SELECT status FROM booking_change_requests WHERE id = ?', [$req['id']]));
    assert_eq('guest', val('SELECT source FROM booking_revisions WHERE booking_id = ?', [$b['id']]));
}

function test_guest_request_declined_and_flag_off_hides_it(): void
{
    [$p, $rt] = dop_fixture();
    $b = dop_booking($p, $rt);
    $url = '/op-stay/manage/' . $b['manage_token'];
    assert_not_contains('Ask to change dates', http('GET', $url)['body']);
    http('POST', $url, ['action' => 'change', 'check_in' => dop_day(12), 'check_out' => dop_day(15), 'adults' => '2']);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM booking_change_requests'));
    save_feature('guest_change_requests', 'on', []);
    [$rid] = create_change_request($p, $b, ['check_in' => dop_day(12), 'check_out' => dop_day(15), 'adults' => '2', 'children' => '0']);
    act_as(owner_of($p), $p);
    http('POST', '/dashboard/bookings/' . $b['id'], ['do' => 'request_decline', 'request' => (string)$rid, 'reason' => 'Full']);
    assert_eq('declined', val('SELECT status FROM booking_change_requests WHERE id = ?', [$rid]));
    assert_eq(1, (int)val("SELECT COUNT(*) FROM email_log WHERE template = 'guest_change_declined'"));
    assert_eq($b['check_in'], reload_booking($b)['check_in']);
}

/* ---------- housekeeping ---------- */

function test_housekeeping_role_sees_only_its_screen(): void
{
    [$p, $rt] = dop_fixture();
    save_feature('housekeeping', 'on', []);
    $b = dop_booking($p, $rt, 0, 2);
    $hk = make_user();
    add_member($p, $hk, 'housekeeping');
    act_as($hk, $p);
    $res = http('GET', '/dashboard');
    assert_status(302, $res);
    $page = http('GET', '/dashboard/housekeeping');
    assert_status(200, $page);
    assert_not_contains('Kamal', $page['body'], 'no guest names');
    assert_not_contains('kamal@example.com', $page['body']);
    assert_contains('Arrival', $page['body']);
    foreach (['/dashboard/bookings', '/dashboard/bookings/' . $b['id'], '/dashboard/calendar', '/dashboard/reports', '/dashboard/team'] as $path) assert_status(403, http('GET', $path), $path);
}

function test_check_out_makes_the_room_dirty_with_a_task_and_cleaning_closes_it(): void
{
    [$p, $rt] = dop_fixture();
    save_feature('housekeeping', 'on', []);
    $b = dop_booking($p, $rt, 0, 1);
    act_as(owner_of($p), $p);
    http('POST', '/dashboard/bookings/' . $b['id'], ['do' => 'check_in']);
    http('POST', '/dashboard/bookings/' . $b['id'], ['do' => 'check_out']);
    $unit = (int)val('SELECT unit_id FROM booking_rooms WHERE booking_id = ?', [$b['id']]);
    assert_eq('dirty', val('SELECT cleaning_status FROM units WHERE id = ?', [$unit]));
    assert_eq(1, (int)val("SELECT COUNT(*) FROM housekeeping_tasks WHERE unit_id = ? AND status = 'open'", [$unit]));
    housekeeping_after_checkout($b);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM housekeeping_tasks'), 'safe to repeat');
    http('POST', '/dashboard/housekeeping', ['do' => 'cleaning', 'unit' => (string)$unit, 'status' => 'clean']);
    assert_eq('clean', val('SELECT cleaning_status FROM units WHERE id = ?', [$unit]));
    assert_eq(0, (int)val("SELECT COUNT(*) FROM housekeeping_tasks WHERE status = 'open'"));
}

function test_repair_never_blocks_a_booked_night(): void
{
    [$p, $rt, $u1] = dop_fixture();
    $bid = make_booking($p, $rt, $u1, dop_day(5), dop_day(7));
    [$id, $err] = report_issue((int)$p['id'], ['title' => 'Leaking roof', 'unit_id' => (string)$u1, 'block_from' => dop_day(6), 'block_to' => dop_day(8)], 1, true);
    assert_eq(null, $id);
    assert_true($err !== null);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM maintenance_issues'));
    assert_eq(0, (int)val("SELECT COUNT(*) FROM availability_blocks WHERE reason = 'maintenance'"));
    [$id] = report_issue((int)$p['id'], ['title' => 'Leaking roof', 'unit_id' => (string)$u1, 'block_from' => dop_day(8), 'block_to' => dop_day(9)], 1, true);
    assert_true($id > 0);
    assert_eq(2, (int)val("SELECT COUNT(*) FROM availability_blocks WHERE reason = 'maintenance'"));
    unset($bid);
}

function test_housekeeping_is_tenant_isolated(): void
{
    [$a] = dop_fixture('op-a', 'OPA');
    [$bp, , $ub] = dop_fixture('op-b', 'OPB');
    save_feature('housekeeping', 'on', []);
    act_as(owner_of($a), $a);
    http('POST', '/dashboard/housekeeping', ['do' => 'cleaning', 'unit' => (string)$ub, 'status' => 'dirty']);
    assert_eq('clean', val('SELECT cleaning_status FROM units WHERE id = ?', [$ub]));
    http('POST', '/dashboard/housekeeping', ['do' => 'task', 'unit' => (string)$ub, 'kind' => 'clean', 'due_date' => dop_day(0)]);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM housekeeping_tasks'));
    unset($bp);
}

/* ---------- support ---------- */

function test_support_ticket_and_internal_notes_stay_private(): void
{
    [$p] = dop_fixture();
    [$other] = dop_fixture('op-b', 'OPB');
    save_feature('support_tickets', 'on', []);
    $admin = make_user(['is_super_admin' => 1]);
    $owner = owner_of($p);
    act_as($owner, $p);
    http('POST', '/dashboard/support', ['subject' => 'Gateway question', 'body' => 'How do I connect PayHere?']);
    $t = row('SELECT * FROM support_tickets');
    assert_eq('open', $t['status']);
    act_as($admin);
    http('POST', '/admin/support/' . $t['id'], ['do' => 'note', 'body' => 'Secret staff note']);
    http('POST', '/admin/support/' . $t['id'], ['do' => 'reply', 'body' => 'Settings → Payments']);
    assert_eq('answered', val('SELECT status FROM support_tickets WHERE id = ?', [$t['id']]));
    act_as($owner, $p);
    $page = http('GET', '/dashboard/support/' . $t['id']);
    assert_contains('Settings → Payments', $page['body']);
    assert_not_contains('Secret staff note', $page['body']);
    act_as(owner_of($other), $other);
    assert_status(404, http('GET', '/dashboard/support/' . $t['id']));
    $desk = make_user();
    add_member($p, $desk, 'front_desk');
    act_as($desk, $p);
    assert_status(403, http('GET', '/dashboard/support'));
    assert_eq(0, (int)val("SELECT COUNT(*) FROM email_log WHERE template = 'support_answer' AND html LIKE '%Secret staff note%'"));
}

function test_support_validates_and_limits(): void
{
    [$p] = dop_fixture();
    [, $e] = open_ticket((int)$p['id'], 1, 'x', 'short');
    assert_true(isset($e['subject']));
    for ($i = 0; $i < 6; $i++) open_ticket((int)$p['id'], 1, "Question $i", 'A longer question text');
    assert_eq(5, (int)val('SELECT COUNT(*) FROM support_tickets'), 'five an hour');
}
