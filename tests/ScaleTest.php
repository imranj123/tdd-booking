<?php
declare(strict_types=1);

// Phase 6: insights (pace, forecast, funnel, direct vs OTA) and combined reports across properties.

function sc_fixture(string $slug, string $code, string $currency = 'LKR'): array
{
    $p = make_property(['slug' => $slug, 'name' => 'SC ' . $slug, 'code' => $code, 'currency' => $currency]);
    $rt = make_room_type($p, 'Room');
    $u = make_unit($p, $rt, 'Room 1');
    return [row('SELECT * FROM properties WHERE id = ?', [$p['id']]), $rt, $u];
}

function sc_pace(array $p, string $takenOn, string $stay, int $nights): void
{
    q('INSERT INTO booking_pace_daily (property_id, taken_on, stay_date, units_available, nights_sold, ota_nights, room_revenue, currency) VALUES (?, ?, ?, 10, ?, 0, ?, ?)',
        [$p['id'], $takenOn, $stay, $nights, $nights * 100, $p['currency']]);
}

function test_pace_shows_pickup_and_unknown_history_as_unknown(): void
{
    [$p] = sc_fixture('sc-a', 'SCA');
    $today = property_today($p);
    $stay = add_days($today, 3);
    sc_pace($p, $today, $stay, 5);
    $r = pace_report($p);
    $m = $r['months'][substr($stay, 0, 7)];
    assert_eq(5, $m['nights']);
    assert_eq(null, $m['pickup_7'], 'no snapshot a week ago: unknown, not zero');
    assert_eq(null, $m['last_year']);
    sc_pace($p, add_days($today, -7), $stay, 2);
    $m = pace_report($p)['months'][substr($stay, 0, 7)];
    assert_eq(3, $m['pickup_7']);
}

function test_forecast_needs_enough_history(): void
{
    [$p] = sc_fixture('sc-a', 'SCA');
    foreach (forecast_report($p) as $r) assert_eq(null, $r['expected'], 'no history: no forecast');
}

function test_funnel_counts_steps_but_not_bots_or_when_off(): void
{
    [$p, $rt] = sc_fixture('sc-a', 'SCA');
    q("UPDATE room_types SET base_rate = '50.00' WHERE id = ?", [$rt]);
    $q = '?' . http_build_query(['check_in' => date('Y-m-d', strtotime('+10 days')), 'check_out' => date('Y-m-d', strtotime('+12 days')), 'adults' => '2', 'children' => '0']);
    http('GET', '/sc-a' . $q);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM funnel_daily'), 'feature off');
    save_feature('advanced_analytics', 'on', []);
    http('GET', '/sc-a' . $q);
    $_SERVER['HTTP_USER_AGENT'] = 'Googlebot/2.1';
    http('GET', '/sc-a' . $q);
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
    $f = funnel_report((int)$p['id'], add_days(property_today($p), -1), property_today($p));
    assert_eq(1, $f['searches'], 'bot not counted');
    assert_eq(1, $f['results']);
    unset($_SERVER['HTTP_USER_AGENT']);
}

function test_channel_trend_splits_direct_and_ota(): void
{
    [$p, $rt, $u] = sc_fixture('sc-a', 'SCA');
    $in = date('Y-m-01', strtotime(property_today($p)));
    $d = make_booking($p, $rt, $u, $in, add_days($in, 2));
    q("UPDATE bookings SET total = '200.00' WHERE id = ?", [$d]);
    $o = make_booking($p, $rt, $u, add_days($in, 3), add_days($in, 4));
    q("UPDATE bookings SET source = 'ota', total = '90.00' WHERE id = ?", [$o]);
    $t = channel_trend($p)[substr($in, 0, 7)];
    assert_eq(2, $t['direct_nights']);
    assert_eq(20000, $t['direct_revenue']);
    assert_eq(1, $t['ota_nights']);
    assert_eq(9000, $t['ota_revenue']);
}

function test_insights_page_needs_flag_and_report_permission(): void
{
    [$p] = sc_fixture('sc-a', 'SCA');
    act_as(owner_of($p), $p);
    assert_status(404, http('GET', '/dashboard/reports/insights'));
    save_feature('advanced_analytics', 'on', []);
    assert_status(200, http('GET', '/dashboard/reports/insights'));
    $desk = make_user();
    add_member($p, $desk, 'front_desk');
    act_as($desk, $p);
    assert_status(403, http('GET', '/dashboard/reports/insights'));
}

function test_portfolio_only_shows_properties_with_report_access_and_splits_currencies(): void
{
    [$a] = sc_fixture('sc-a', 'SCA', 'LKR');
    [$b] = sc_fixture('sc-b', 'SCB', 'USD');
    [$c] = sc_fixture('sc-c', 'SCC', 'LKR');
    [$d] = sc_fixture('sc-d', 'SCD', 'LKR');
    $u = make_user();
    add_member($a, $u, 'owner');
    add_member($b, $u, 'manager');
    add_member($c, $u, 'front_desk'); // no report access here
    unset($d);                         // not a member at all
    act_as($u);
    assert_status(404, http('GET', '/account/portfolio'), 'feature off');
    save_feature('portfolio_reports', 'on', []);
    $ids = array_map(fn($p) => (int)$p['id'], portfolio_properties($u));
    sort($ids);
    assert_eq([(int)$a['id'], (int)$b['id']], $ids);
    $res = http('GET', '/account/portfolio');
    assert_status(200, $res);
    assert_contains('SC sc-a', $res['body']);
    assert_contains('SC sc-b', $res['body']);
    assert_not_contains('SC sc-c', $res['body']);
    assert_not_contains('SC sc-d', $res['body']);
    assert_contains('Total in LKR', $res['body']);
    assert_contains('Total in USD', $res['body']);
    $r = portfolio_report(portfolio_properties($u), date('Y-m-01'), date('Y-m-t'));
    assert_eq(['LKR', 'USD'], array_keys($r['totals']), 'never one total across currencies');
}

function test_portfolio_group_filter_cannot_reach_other_groups(): void
{
    [$a] = sc_fixture('sc-a', 'SCA');
    [$b] = sc_fixture('sc-b', 'SCB');
    $org = insert('organisations', ['name' => 'Hill Group', 'created_at' => now(), 'updated_at' => now()]);
    $other = insert('organisations', ['name' => 'Other Group', 'created_at' => now(), 'updated_at' => now()]);
    q('UPDATE properties SET organisation_id = ? WHERE id = ?', [$org, $a['id']]);
    save_feature('portfolio_reports', 'on', []);
    $u = make_user();
    add_member($a, $u, 'owner');
    add_member($b, $u, 'owner');
    assert_eq(1, count(portfolio_properties($u, $org)));
    act_as($u);
    $res = http('GET', '/account/portfolio?org=' . $other);
    assert_status(200, $res, 'unknown group falls back to all of their own properties');
    assert_not_contains('Other Group', $res['body']);
}

function test_admin_groups_page_is_admin_only(): void
{
    [$p] = sc_fixture('sc-a', 'SCA');
    act_as(owner_of($p), $p);
    assert_status(403, http('GET', '/admin/organisations'));
    act_as(make_user(['is_super_admin' => 1]));
    http('POST', '/admin/organisations', ['do' => 'create', 'name' => 'Coast Group']);
    $org = (int)val("SELECT id FROM organisations WHERE name = 'Coast Group'");
    http('POST', '/admin/organisations', ['do' => 'assign', 'property_id' => (string)$p['id'], 'organisation_id' => (string)$org]);
    assert_eq($org, (int)val('SELECT organisation_id FROM properties WHERE id = ?', [$p['id']]));
}
