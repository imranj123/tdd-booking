<?php
declare(strict_types=1);

// Phase 8: guest growth extras.

function p8_fixture(string $slug, string $code): array
{
    $p = make_property(['slug' => $slug, 'name' => 'P8 ' . $slug, 'code' => $code]);
    $rt = make_room_type($p, 'Garden Room');
    $u = make_unit($p, $rt, 'Garden 1');
    return [$p, $rt, $u];
}

function p8_days(int $n): string { return date('Y-m-d', strtotime("+$n days")); }

/* ---------- review requests ---------- */

function test_review_link_only_when_feature_on_and_link_saved(): void
{
    [$p, $rt, $u] = p8_fixture('p8-rev', 'PRV');
    $bid = make_booking($p, $rt, $u, p8_days(-4), p8_days(-1), 'checked_out');
    $b = row('SELECT * FROM bookings WHERE id = ?', [$bid]);
    $p = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    assert_true(!review_can_ask($p, $b), 'feature off');
    save_feature('review_requests', 'on', []);
    assert_true(!review_can_ask($p, $b), 'no link saved');
    q('UPDATE properties SET review_url = ? WHERE id = ?', ['https://g.page/r/abc/review', $p['id']]);
    $p = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    assert_true(review_can_ask($p, $b));
    assert_contains('Leave a review', http('GET', '/p8-rev/manage/' . $b['manage_token'])['body']);

    $res = http('GET', '/p8-rev/thanks/' . $b['manage_token']);
    assert_status(302, $res);
    assert_eq('https://g.page/r/abc/review', $res['headers']['Location'] ?? '');
    $first = val('SELECT review_clicked_at FROM bookings WHERE id = ?', [$bid]);
    assert_true($first !== null, 'click recorded');
    http('GET', '/p8-rev/thanks/' . $b['manage_token']);
    assert_eq($first, val('SELECT review_clicked_at FROM bookings WHERE id = ?', [$bid]), 'first click kept');
    assert_status(404, http('GET', '/p8-rev/thanks/' . str_repeat('ab', 24)));
}

function test_review_not_offered_before_the_stay_or_for_ota_and_test_bookings(): void
{
    [$p, $rt, $u] = p8_fixture('p8-rev2', 'PRW');
    save_feature('review_requests', 'on', []);
    q('UPDATE properties SET review_url = ? WHERE id = ?', ['https://g.page/r/abc/review', $p['id']]);
    $p = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    $future = row('SELECT * FROM bookings WHERE id = ?', [make_booking($p, $rt, $u, p8_days(3), p8_days(5))]);
    assert_true(!review_can_ask($p, $future), 'stay not over');
    assert_status(404, http('GET', '/p8-rev2/thanks/' . $future['manage_token']));
    $ota = make_booking($p, $rt, $u, p8_days(-6), p8_days(-5), 'checked_out');
    q("UPDATE bookings SET source = 'ota' WHERE id = ?", [$ota]);
    assert_true(!review_can_ask($p, row('SELECT * FROM bookings WHERE id = ?', [$ota])), 'OTA');
    $test = make_booking($p, $rt, $u, p8_days(-8), p8_days(-7), 'checked_out');
    q('UPDATE bookings SET is_test = 1 WHERE id = ?', [$test]);
    assert_true(!review_can_ask($p, row('SELECT * FROM bookings WHERE id = ?', [$test])), 'test booking');
}

function test_after_stay_email_carries_the_review_button(): void
{
    [$p, $rt, $u] = p8_fixture('p8-rev3', 'PRX');
    save_feature('guest_messages', 'on', []);
    save_feature('review_requests', 'on', []);
    q('UPDATE properties SET review_url = ? WHERE id = ?', ['https://g.page/r/xyz/review', $p['id']]);
    q('INSERT INTO guest_message_settings (property_id, kind, is_enabled, days, updated_at) VALUES (?, ?, 1, 1, ?)', [$p['id'], 'post_stay', now()]);
    $bid = make_booking($p, $rt, $u, p8_days(-5), p8_days(-2), 'checked_out');
    send_guest_messages();
    $html = (string)val("SELECT html FROM email_log WHERE template = 'guest_post_stay' AND booking_id = ?", [$bid]);
    assert_contains('Leave a review', $html);
    assert_contains('/p8-rev3/thanks/', $html);
}

function test_review_settings_validate_link_and_stay_per_property(): void
{
    [$a] = p8_fixture('p8-reva', 'PRA');
    [$b] = p8_fixture('p8-revb', 'PRB');
    act_as(owner_of($a), $a);
    assert_status(404, http('GET', '/dashboard/settings/growth'), 'hidden while off');
    save_feature('review_requests', 'selected', [(int)$a['id']]);
    assert_status(200, http('GET', '/dashboard/settings/growth'));
    $bad = http('POST', '/dashboard/settings/growth', ['review_url' => 'javascript:alert(1)']);
    assert_contains('starting with https://', $bad['body']);
    http('POST', '/dashboard/settings/growth', ['review_url' => 'https://g.page/r/aaa/review']);
    assert_eq('https://g.page/r/aaa/review', val('SELECT review_url FROM properties WHERE id = ?', [$a['id']]));
    assert_eq(null, val('SELECT review_url FROM properties WHERE id = ?', [$b['id']]), 'other property untouched');
    act_as(owner_of($b), $b);
    assert_status(404, http('GET', '/dashboard/settings/growth'), 'not switched on for B');
}

/* ---------- "Best price here" badge ---------- */

function test_direct_badge_and_perks_show_only_when_on_and_per_property(): void
{
    [$a] = p8_fixture('p8-dpa', 'PDA');
    [$b] = p8_fixture('p8-dpb', 'PDB');
    q('UPDATE properties SET direct_badge = ?, direct_perks = ? WHERE id IN (?, ?)', ['Lowest price here', "Free breakfast\nLate check-out", $a['id'], $b['id']]);
    assert_true(!str_contains(http('GET', '/p8-dpa')['body'], 'Free breakfast'), 'feature off');
    save_feature('direct_perks', 'selected', [(int)$a['id']]);
    $body = http('GET', '/p8-dpa')['body'];
    assert_contains('Lowest price here', $body);
    assert_contains('Free breakfast', $body);
    assert_true(!str_contains(http('GET', '/p8-dpb')['body'], 'Free breakfast'), 'B not switched on');
}

function test_direct_perks_settings_limit_lines_and_escape(): void
{
    [$a] = p8_fixture('p8-dpc', 'PDC');
    save_feature('direct_perks', 'on', []);
    act_as(owner_of($a), $a);
    $bad = http('POST', '/dashboard/settings/growth', ['direct_badge' => '', 'direct_perks' => "a\nb\nc\nd\ne"]);
    assert_contains('Up to four lines', $bad['body']);
    http('POST', '/dashboard/settings/growth', ['direct_badge' => 'Best <b>rate</b>', 'direct_perks' => "Free <i>tea</i>"]);
    $body = http('GET', '/p8-dpc')['body'];
    assert_contains('Best &lt;b&gt;rate&lt;/b&gt;', $body);
    assert_contains('Free &lt;i&gt;tea&lt;/i&gt;', $body);
}
