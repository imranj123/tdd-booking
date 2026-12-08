<?php
declare(strict_types=1);

function cal_fixture(): array
{
    $p = make_property();
    $rt = make_room_type($p, 'Suite');
    return [$p, $rt, make_unit($p, $rt, 'Suite 1'), make_unit($p, $rt, 'Suite 2')];
}

function blocks_for(int $unit): array
{
    return array_column(rows('SELECT date, reason FROM availability_blocks WHERE unit_id = ? ORDER BY date', [$unit]), 'reason', 'date');
}

function test_block_and_unblock_a_range(): void
{
    [$p, , $u1, $u2] = cal_fixture();
    $r = block_dates((int)$p['id'], [$u1, $u2], '2030-01-10', '2030-01-12', 'maintenance', 'Painting');
    assert_true($r['ok']);
    assert_eq(6, $r['count']);
    assert_eq(['2030-01-10' => 'maintenance', '2030-01-11' => 'maintenance', '2030-01-12' => 'maintenance'], blocks_for($u1));
    $r = block_dates((int)$p['id'], [$u1], '2030-01-12', '2030-01-13', 'owner_block', null);
    assert_eq('owner_block', blocks_for($u1)['2030-01-12'], 'reblocking changes the reason');
    $r = unblock_dates((int)$p['id'], [$u1], '2030-01-11', '2030-01-12');
    assert_true($r['ok']);
    assert_eq(['2030-01-10' => 'maintenance', '2030-01-13' => 'owner_block'], blocks_for($u1));
    assert_eq(1, (int)val("SELECT COUNT(*) FROM activity_logs WHERE action = 'calendar.unblocked'"));
}

function test_cannot_block_or_unblock_booked_nights(): void
{
    [$p, $rt, $u1] = cal_fixture();
    make_booking($p, $rt, $u1, '2030-01-10', '2030-01-12'); // nights 10 and 11
    $r = block_dates((int)$p['id'], [$u1], '2030-01-08', '2030-01-10', 'owner_block', null);
    assert_false($r['ok']);
    assert_contains('Suite 1: 10 Jan', $r['error']);
    assert_eq(['2030-01-10' => 'booked', '2030-01-11' => 'booked'], blocks_for($u1), 'all or nothing');
    $r = unblock_dates((int)$p['id'], [$u1], '2030-01-10', '2030-01-11');
    assert_false($r['ok']);
    assert_eq(2, count(blocks_for($u1)));
    // Check-out day is free.
    assert_true(block_dates((int)$p['id'], [$u1], '2030-01-12', '2030-01-12', 'owner_block', null)['ok']);
}

function test_live_hold_blocks_but_expired_hold_is_free(): void
{
    [$p, $rt, $u1, $u2] = cal_fixture();
    make_booking($p, $rt, $u1, '2030-02-01', '2030-02-03', 'pending', date('Y-m-d H:i:s', time() + 900));
    make_booking($p, $rt, $u2, '2030-02-01', '2030-02-03', 'pending', date('Y-m-d H:i:s', time() - 60));
    assert_false(block_dates((int)$p['id'], [$u1], '2030-02-01', '2030-02-01', 'owner_block', null)['ok'], 'live hold');
    assert_true(block_dates((int)$p['id'], [$u2], '2030-02-01', '2030-02-02', 'owner_block', null)['ok'], 'expired hold');
    assert_eq(['2030-02-01' => 'owner_block', '2030-02-02' => 'owner_block'], blocks_for($u2));
    $cells = calendar_cells((int)$p['id'], '2030-02-01', '2030-02-04');
    assert_eq('booking_hold', $cells[$u1]['2030-02-01']['state']);
}

function test_block_validation(): void
{
    [$p, , $u1] = cal_fixture();
    assert_false(block_dates((int)$p['id'], [], '2030-01-01', '2030-01-02', 'owner_block', null)['ok']);
    assert_false(block_dates((int)$p['id'], [$u1], '2030-01-05', '2030-01-02', 'owner_block', null)['ok']);
    assert_false(block_dates((int)$p['id'], [$u1], '2030-01-01', '2031-06-01', 'owner_block', null)['ok'], 'too long');
    assert_false(block_dates((int)$p['id'], [$u1], '2030-01-01', '2030-01-02', 'booked', null)['ok'], 'reason');
    assert_eq([], blocks_for($u1));
}

function test_calendar_page_shows_states_and_booking(): void
{
    [$p, $rt, $u1, $u2] = cal_fixture();
    $bid = make_booking($p, $rt, $u1, '2030-01-10', '2030-01-12');
    block_dates((int)$p['id'], [$u2], '2030-01-10', '2030-01-10', 'maintenance', 'Leak');
    act_as(owner_of($p), $p);
    $res = http('GET', '/dashboard/calendar?start=2030-01-09&days=14');
    assert_status(200, $res);
    assert_contains(val('SELECT reference FROM bookings WHERE id = ?', [$bid]), $res['body']);
    assert_contains('c-maintenance', $res['body']);
    assert_contains('Leak', $res['body']);
}

function test_front_desk_can_block_through_calendar(): void
{
    [$p, , $u1] = cal_fixture();
    $u = make_user();
    add_member($p, $u, 'front_desk');
    act_as($u, $p);
    assert_status(302, http('POST', '/dashboard/calendar', ['do' => 'block', 'units' => [(string)$u1], 'from' => '2030-03-01', 'to' => '2030-03-02', 'reason' => 'owner_block', 'note' => '']));
    assert_eq(2, count(blocks_for($u1)));
}

function test_calendar_is_isolated_between_properties(): void
{
    [$a] = cal_fixture();
    [$b, $rtB, $uB] = cal_fixture();
    make_booking($b, $rtB, $uB, '2030-01-10', '2030-01-12');
    act_as(owner_of($a), $a);
    http('POST', '/dashboard/calendar', ['do' => 'block', 'units' => [(string)$uB], 'from' => '2030-03-01', 'to' => '2030-03-02', 'reason' => 'owner_block', 'note' => '']);
    http('POST', '/dashboard/calendar', ['do' => 'unblock', 'units' => [(string)$uB], 'from' => '2030-01-10', 'to' => '2030-01-11']);
    assert_eq(['2030-01-10' => 'booked', '2030-01-11' => 'booked'], blocks_for($uB));
    $body = http('GET', '/dashboard/calendar?start=2030-01-09')['body'];
    assert_not_contains('TST-', $body);
    assert_false(block_dates((int)$a['id'], [$uB], '2030-03-01', '2030-03-01', 'owner_block', null)['ok']);
}
