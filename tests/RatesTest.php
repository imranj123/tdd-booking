<?php
declare(strict_types=1);

// Price resolver, minimum nights and season overlap rules. 2030-01-04 is a Friday.

function rates_fixture(): array
{
    $p = make_property();
    $rt = make_room_type($p, 'Suite'); // base 10000.00
    return [$p, row('SELECT * FROM room_types WHERE id = ?', [$rt])];
}

function test_resolver_uses_base_rate_without_a_season(): void
{
    [$p, $rt] = rates_fixture();
    assert_eq('10000.00', nightly_rate($p, $rt, '2030-01-02'));
    assert_eq('10000.00', nightly_rate($p, $rt, '2030-01-04'), 'weekend night without a season is still base');
    assert_eq(1, min_nights($p, $rt, '2030-01-02'));
}

function test_resolver_uses_season_and_weekend_rates(): void
{
    [$p, $rt] = rates_fixture();
    make_season($p, (int)$rt['id'], '2030-01-01', '2030-01-31', '15000.00', '18000.00');
    assert_eq('15000.00', nightly_rate($p, $rt, '2030-01-03'), 'Thursday');
    assert_eq('18000.00', nightly_rate($p, $rt, '2030-01-04'), 'Friday night');
    assert_eq('18000.00', nightly_rate($p, $rt, '2030-01-05'), 'Saturday night');
    assert_eq('15000.00', nightly_rate($p, $rt, '2030-01-06'), 'Sunday night');
}

function test_season_without_weekend_rate_uses_nightly_rate_every_night(): void
{
    [$p, $rt] = rates_fixture();
    make_season($p, (int)$rt['id'], '2030-01-01', '2030-01-31', '15000.00');
    assert_eq('15000.00', nightly_rate($p, $rt, '2030-01-04'));
}

function test_custom_weekend_nights(): void
{
    [$p, $rt] = rates_fixture();
    q('UPDATE properties SET weekend_nights = ? WHERE id = ?', ['[6, 0]', $p['id']]);
    $p = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    make_season($p, (int)$rt['id'], '2030-01-01', '2030-01-31', '15000.00', '18000.00');
    assert_eq('15000.00', nightly_rate($p, $rt, '2030-01-04'), 'Friday no longer weekend');
    assert_eq('18000.00', nightly_rate($p, $rt, '2030-01-06'), 'Sunday is weekend');
}

function test_season_boundaries_are_inclusive(): void
{
    [$p, $rt] = rates_fixture();
    make_season($p, (int)$rt['id'], '2030-01-14', '2030-01-16', '20000.00', null, 3);
    $plan = rate_plan($p, $rt, '2030-01-13', '2030-01-18');
    assert_eq(['2030-01-13', '2030-01-14', '2030-01-15', '2030-01-16', '2030-01-17'], array_keys($plan));
    assert_eq('10000.00', $plan['2030-01-13']['rate'], 'night before');
    assert_eq('20000.00', $plan['2030-01-14']['rate'], 'first night');
    assert_eq('20000.00', $plan['2030-01-16']['rate'], 'last night');
    assert_eq('10000.00', $plan['2030-01-17']['rate'], 'night after');
}

function test_all_room_types_season_applies_to_each_room_type(): void
{
    [$p, $rt] = rates_fixture();
    make_season($p, null, '2030-02-01', '2030-02-10', '12500.00');
    assert_eq('12500.00', nightly_rate($p, $rt, '2030-02-05'));
}

function test_min_nights_comes_from_the_check_in_night(): void
{
    [$p, $rt] = rates_fixture();
    make_season($p, (int)$rt['id'], '2030-01-14', '2030-01-20', '20000.00', null, 3);
    assert_eq(1, min_nights($p, $rt, '2030-01-12'), 'starts before the season');
    assert_eq(3, min_nights($p, $rt, '2030-01-14'));
    assert_eq(3, min_nights($p, $rt, '2030-01-20'), 'last season night');
    assert_eq(1, min_nights($p, $rt, '2030-01-21'));
}

function test_resolver_refuses_room_type_of_another_property(): void
{
    [$p, $rt] = rates_fixture();
    $other = make_property();
    assert_throws(fn() => nightly_rate($other, $rt, '2030-01-02'));
}

function test_overlapping_seasons_are_rejected(): void
{
    [$p, $rt] = rates_fixture();
    $rt2 = make_room_type($p, 'Garden');
    make_season($p, (int)$rt['id'], '2030-01-10', '2030-01-20', '15000.00', null, 1, 'Peak');
    $in = fn($rtId, $s, $e) => ['name' => 'X', 'room_type_id' => (string)$rtId, 'start_date' => $s, 'end_date' => $e, 'nightly_rate' => '100', 'weekend_rate' => '', 'min_nights' => '1'];

    [, $err] = validate_season((int)$p['id'], $in($rt['id'], '2030-01-20', '2030-01-25'));
    assert_contains('Peak', $err['start_date'] ?? '', 'shares the last night');
    [, $err] = validate_season((int)$p['id'], $in('', '2030-01-15', '2030-01-16'));
    assert_true(isset($err['start_date']), 'all room types overlaps a specific season');
    [, $err] = validate_season((int)$p['id'], $in($rt['id'], '2030-01-21', '2030-01-25'));
    assert_eq([], $err, 'back-to-back is fine');
    [, $err] = validate_season((int)$p['id'], $in($rt2, '2030-01-12', '2030-01-14'));
    assert_eq([], $err, 'another room type is fine');
    [, $err] = validate_season((int)$p['id'], $in($rt['id'], '2030-01-25', '2030-01-21'));
    assert_true(isset($err['end_date']), 'end before start');
}

function test_season_form_rejects_overlap_and_logs_changes(): void
{
    [$p, $rt] = rates_fixture();
    $u = owner_of($p);
    act_as($u, $p);
    $data = ['name' => 'High', 'room_type_id' => (string)$rt['id'], 'start_date' => '2030-03-01', 'end_date' => '2030-03-31', 'nightly_rate' => '15000', 'weekend_rate' => '17000', 'min_nights' => '2'];
    assert_status(302, http('POST', '/dashboard/rates/seasons/new', $data));
    $res = http('POST', '/dashboard/rates/seasons/new', ['name' => 'Clash'] + $data);
    assert_status(200, $res);
    assert_contains('overlap', $res['body']);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM rate_seasons WHERE property_id = ?', [$p['id']]));
    assert_eq(1, (int)val("SELECT COUNT(*) FROM activity_logs WHERE action = 'rates.season_created' AND property_id = ?", [$p['id']]));
    $sid = (int)val('SELECT id FROM rate_seasons WHERE property_id = ?', [$p['id']]);
    assert_status(302, http('POST', "/dashboard/rates/seasons/$sid", ['nightly_rate' => '16000'] + $data), 'editing itself is not an overlap');
    assert_eq('16000.00', val('SELECT nightly_rate FROM rate_seasons WHERE id = ?', [$sid]));
}

function test_rates_page_shows_preview(): void
{
    [$p, $rt] = rates_fixture();
    make_season($p, (int)$rt['id'], '2030-01-01', '2030-01-31', '15000.00', '18000.00', 2, 'January');
    act_as(owner_of($p), $p);
    $res = http('GET', '/dashboard/rates?room_type=' . $rt['id'] . '&month=2030-01');
    assert_status(200, $res);
    assert_contains('18,000.00', $res['body']);
    assert_contains('Fri 4 Jan', $res['body']);
}

function test_seasons_are_isolated_between_properties(): void
{
    [$a] = rates_fixture();
    [$b, $rtB] = rates_fixture();
    $sid = make_season($b, (int)$rtB['id'], '2030-01-01', '2030-01-31', '15000.00', null, 1, 'Bravo secret season');
    act_as(owner_of($a), $a);
    assert_status(404, http('GET', "/dashboard/rates/seasons/$sid"));
    assert_status(404, http('POST', '/dashboard/rates', ['do' => 'delete', 'season_id' => (string)$sid]));
    assert_status(200, http('POST', '/dashboard/rates/seasons/new', ['name' => 'X', 'room_type_id' => (string)$rtB['id'], 'start_date' => '2030-05-01', 'end_date' => '2030-05-02', 'nightly_rate' => '1', 'weekend_rate' => '', 'min_nights' => '1']), 'other property\'s room type is not a valid option');
    assert_eq(0, (int)val('SELECT COUNT(*) FROM rate_seasons WHERE property_id = ?', [$a['id']]), 'not saved for another property\'s room type');
    assert_not_contains('Bravo secret season', http('GET', '/dashboard/rates?show=all')['body']);
    assert_eq(1, (int)val('SELECT COUNT(*) FROM rate_seasons WHERE id = ?', [$sid]));
}

function test_front_desk_can_view_rates_but_not_change_them(): void
{
    [$p, $rt] = rates_fixture();
    $u = make_user();
    add_member($p, $u, 'front_desk');
    act_as($u, $p);
    assert_status(200, http('GET', '/dashboard/rates'));
    assert_status(403, http('GET', '/dashboard/rates/seasons/new'));
    assert_status(403, http('POST', '/dashboard/rates', ['do' => 'weekend', 'weekend' => ['0']]));
}
