<?php
declare(strict_types=1);

// Session 8: OTA sync over iCal.

function ic_day(int $n): string { return add_days(date('Y-m-d'), $n); }
function ic_ymd(int $n): string { return str_replace('-', '', ic_day($n)); }

function ic_fixture(array $o = []): array
{
    $p = make_property(['code' => 'ICL'] + $o);
    $rt = make_room_type($p, 'Garden Room');
    $u1 = make_unit($p, $rt, 'Garden 1');
    $u2 = make_unit($p, $rt, 'Garden 2');
    return [$p, $rt, $u1, $u2];
}

// Serves $feeds[url] to ical_fetch.
function ic_serve(array $feeds): void
{
    $GLOBALS['__http_fake'] = function ($m, $url) use ($feeds) {
        return isset($feeds[$url]) ? ['status' => 200, 'body' => $feeds[$url]] : ['status' => 404, 'body' => ''];
    };
}

// Booking.com style export: all-day events, "CLOSED - Not available".
function ic_booking_com(array $ranges): string
{
    $s = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Booking.com//NONSGML Booking.com//EN\r\nCALSCALE:GREGORIAN\r\n";
    foreach ($ranges as $i => [$a, $b]) {
        $s .= "BEGIN:VEVENT\r\nDTSTAMP:20261201T000000Z\r\nDTSTART;VALUE=DATE:" . ic_ymd($a) . "\r\nDTEND;VALUE=DATE:" . ic_ymd($b)
            . "\r\nUID:bc" . ($i + 1) . "a7f3e9b2c4d1@booking.com\r\nSUMMARY:CLOSED - Not available\r\nEND:VEVENT\r\n";
    }
    return $s . "END:VCALENDAR\r\n";
}

// Airbnb style export: reservations and blocked dates, folded DESCRIPTION lines.
function ic_airbnb(array $events): string
{
    $s = "BEGIN:VCALENDAR\r\nPRODID;X-RICAL-TZSOURCE=TZINFO:-//Airbnb Inc//Hosting Calendar 1.0//EN\r\nCALSCALE:GREGORIAN\r\nVERSION:2.0\r\n";
    foreach ($events as [$uid, $a, $b, $summary]) {
        $s .= "BEGIN:VEVENT\r\nDTEND;VALUE=DATE:" . ic_ymd($b) . "\r\nDTSTART;VALUE=DATE:" . ic_ymd($a) . "\r\nUID:$uid\r\n"
            . "DESCRIPTION:Reservation URL: https://www.airbnb.com/hosting/reservations/details/HMABCDE\r\n 12345\\nPhone Number (Last 4 Digits): 1234\r\n"
            . "SUMMARY:$summary\r\nEND:VEVENT\r\n";
    }
    return $s . "END:VCALENDAR\r\n";
}

function ic_connect(array $p, int $unit, string $channel, string $url): array
{
    [$id, $err] = ical_add_connection((int)$p['id'], $unit, $channel, '', $url);
    assert_eq(null, $err);
    return ical_connection((int)$p['id'], $id);
}

function ic_blocks(int $unit): array
{
    return array_column(rows('SELECT date, reason FROM availability_blocks WHERE unit_id = ? ORDER BY date', [$unit]), 'reason', 'date');
}

/* ---------- Parsing ---------- */

function test_ical_parses_all_day_events_with_exclusive_end(): void
{
    $ev = ical_parse("BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:a1\r\nDTSTART;VALUE=DATE:20301220\r\nDTEND;VALUE=DATE:20301223\r\nSUMMARY:Reserved\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
    assert_eq(1, count($ev));
    assert_eq(['a1', '2030-12-20', '2030-12-23', 'Reserved'], [$ev[0]['uid'], $ev[0]['start'], $ev[0]['end'], $ev[0]['summary']]);
    assert_eq(['2030-12-20', '2030-12-21', '2030-12-22'], date_range($ev[0]['start'], $ev[0]['end']), 'DTEND is exclusive: 3 nights');
}

function test_ical_parses_date_times_and_timezones(): void
{
    $doc = "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:utc\nDTSTART:20301219T200000Z\nDTEND:20301221T053000Z\nEND:VEVENT\n"
        . "BEGIN:VEVENT\nUID:tz\nDTSTART;TZID=America/New_York:20301220T150000\nDTEND;TZID=America/New_York:20301222T110000\nEND:VEVENT\n"
        . "BEGIN:VEVENT\nUID:float\nDTSTART:20301220T140000\nEND:VEVENT\n"
        . "BEGIN:VEVENT\nUID:dur\nDTSTART;VALUE=DATE:20301220\nDURATION:P4D\nEND:VEVENT\n"
        . "BEGIN:VEVENT\nUID:gone\nSTATUS:CANCELLED\nDTSTART;VALUE=DATE:20301220\nDTEND;VALUE=DATE:20301221\nEND:VEVENT\nEND:VCALENDAR\n";
    $by = array_column(ical_parse($doc, 'Asia/Colombo'), null, 'uid');
    // 20:00 UTC = 01:30 next day in Colombo (+05:30).
    assert_eq(['2030-12-20', '2030-12-21'], [$by['utc']['start'], $by['utc']['end']]);
    // 15:00 New York = 01:30 next day in Colombo.
    assert_eq(['2030-12-21', '2030-12-22'], [$by['tz']['start'], $by['tz']['end']]);
    assert_eq(['2030-12-20', '2030-12-21'], [$by['float']['start'], $by['float']['end']], 'no DTEND = one night');
    assert_eq('2030-12-24', $by['dur']['end']);
    assert_true(!isset($by['gone']), 'cancelled events are skipped');
}

function test_ical_parses_multi_month_events_and_folded_lines(): void
{
    $doc = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:long-stay-\r\n 0001@airbnb.com\r\nDTSTART;VALUE=DATE:20310125\r\nDTEND;VALUE=DATE:20310305\r\nSUMMARY:Re\r\n served\r\nEND:VEVENT\r\nEND:VCALENDAR";
    $ev = ical_parse($doc)[0];
    assert_eq('long-stay-0001@airbnb.com', $ev['uid']);
    assert_eq('Reserved', $ev['summary']);
    assert_eq(39, count(date_range($ev['start'], $ev['end'])), '25 Jan → 5 Mar spans February');
}

/* ---------- Import ---------- */

function test_ical_import_blocks_dates_from_booking_com_and_airbnb(): void
{
    [$p, , $u1, $u2] = ic_fixture();
    ic_serve(['https://admin.booking.com/hotel/ical/1.ics' => ic_booking_com([[10, 13]]),
        'https://www.airbnb.com/calendar/ical/9.ics' => ic_airbnb([['1418fb94e984-1@airbnb.com', 20, 22, 'Reserved']])]);
    $bc = ic_connect($p, $u1, 'booking_com', 'https://admin.booking.com/hotel/ical/1.ics');
    $ab = ic_connect($p, $u2, 'airbnb', 'https://www.airbnb.com/calendar/ical/9.ics');
    $r = ical_sync_connection($bc);
    assert_true($r['ok']);
    assert_eq(1, $r['events']);
    assert_eq([ic_day(10) => 'ota_block', ic_day(11) => 'ota_block', ic_day(12) => 'ota_block'], ic_blocks($u1));
    assert_true(ical_sync_connection($ab)['ok']);
    assert_eq([ic_day(20) => 'ota_block', ic_day(21) => 'ota_block'], ic_blocks($u2));
    $c = ical_connection((int)$p['id'], (int)$bc['id']);
    assert_eq(['ok', 1, 0], [$c['last_import_status'], (int)$c['events_count'], (int)$c['fail_count']]);
    assert_contains('Booking.com', (string)val('SELECT note FROM availability_blocks WHERE unit_id = ? LIMIT 1', [$u1]));
    assert_eq(1, (int)val("SELECT COUNT(*) FROM activity_logs WHERE action = 'ical.imported' AND property_id = ? AND entity_id = ?", [$p['id'], $bc['id']]));
}

function test_ical_import_url_is_stored_encrypted(): void
{
    [$p, , $u1] = ic_fixture();
    ic_serve([]);
    $c = ic_connect($p, $u1, 'airbnb', 'https://www.airbnb.com/calendar/ical/123.ics?s=secretpart');
    assert_not_contains('secretpart', (string)$c['import_url']);
    assert_eq('https://www.airbnb.com/calendar/ical/123.ics?s=secretpart', ical_import_url($c));
}

function test_ical_reimport_upserts_moves_and_removes_without_duplicates(): void
{
    [$p, , $u1] = ic_fixture();
    $url = 'https://admin.booking.com/a.ics';
    ic_serve([$url => ic_booking_com([[10, 12], [30, 31]])]);
    $c = ic_connect($p, $u1, 'booking_com', $url);
    ical_sync_connection($c);
    ical_sync_connection($c);
    assert_eq(2, (int)val('SELECT COUNT(*) FROM external_events WHERE connection_id = ?', [$c['id']]), 'same UIDs are updated, not added');
    assert_eq(3, count(ic_blocks($u1)));
    // Event 1 moves by a day, event 2 disappears.
    ic_serve([$url => ic_booking_com([[11, 13]])]);
    assert_true(ical_sync_connection(ical_connection((int)$p['id'], (int)$c['id']))['ok']);
    assert_eq([ic_day(11) => 'ota_block', ic_day(12) => 'ota_block'], ic_blocks($u1));
    assert_eq(1, (int)val('SELECT COUNT(*) FROM external_events WHERE connection_id = ?', [$c['id']]));
}

function test_ical_two_channels_on_same_nights_keep_the_block_until_both_free(): void
{
    [$p, , $u1] = ic_fixture();
    ic_serve(['https://a.example.com/bc.ics' => ic_booking_com([[10, 12]]), 'https://a.example.com/ab.ics' => ic_airbnb([['x1@airbnb.com', 11, 13, 'Airbnb (Not available)']])]);
    $bc = ic_connect($p, $u1, 'booking_com', 'https://a.example.com/bc.ics');
    $ab = ic_connect($p, $u1, 'airbnb', 'https://a.example.com/ab.ics');
    ical_sync_connection($bc);
    ical_sync_connection($ab);
    assert_eq(3, count(ic_blocks($u1)), 'nights 10, 11, 12, one row each');
    ic_serve(['https://a.example.com/bc.ics' => ic_booking_com([]), 'https://a.example.com/ab.ics' => ic_airbnb([['x1@airbnb.com', 11, 13, 'Airbnb (Not available)']])]);
    ical_sync_connection(ical_connection((int)$p['id'], (int)$bc['id']));
    assert_eq([ic_day(11) => 'ota_block', ic_day(12) => 'ota_block'], ic_blocks($u1), 'Airbnb still holds 11 and 12');
}

function test_ical_ignores_our_own_exported_uids(): void
{
    [$p, , $u1] = ic_fixture();
    $doc = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:tdd-ICL-2612-ABCD@thedifferencedigital.com\r\nDTSTART;VALUE=DATE:" . ic_ymd(5) . "\r\nDTEND;VALUE=DATE:" . ic_ymd(7)
        . "\r\nSUMMARY:Not available\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    ic_serve(['https://x.example.com/c.ics' => $doc]);
    $c = ic_connect($p, $u1, 'other', 'https://x.example.com/c.ics');
    $r = ical_sync_connection($c);
    assert_eq(0, $r['events']);
    assert_eq([], ic_blocks($u1));
}

function test_ical_failure_keeps_last_good_data_and_alerts_after_three(): void
{
    [$p, , $u1] = ic_fixture();
    owner_of($p);
    $url = 'https://admin.booking.com/f.ics';
    ic_serve([$url => ic_booking_com([[10, 12]])]);
    $c = ic_connect($p, $u1, 'booking_com', $url);
    ical_sync_connection($c);
    ic_serve([]); // 404 from now on
    for ($i = 1; $i <= 3; $i++) {
        $r = ical_sync_connection(ical_connection((int)$p['id'], (int)$c['id']));
        assert_false($r['ok']);
        assert_contains('HTTP 404', $r['error']);
    }
    $c = ical_connection((int)$p['id'], (int)$c['id']);
    assert_eq(['error', 3], [$c['last_import_status'], (int)$c['fail_count']]);
    assert_eq(2, count(ic_blocks($u1)), 'last good blocks kept');
    assert_true((int)val("SELECT COUNT(*) FROM email_log WHERE template = 'ical_failing'") >= 1);
    // A garbage response is an error too.
    ic_serve([$url => '<html>login</html>']);
    assert_contains('not return an iCal', ical_sync_connection($c)['error']);
}

function test_ical_fetch_rejects_unsafe_urls(): void
{
    assert_contains('http and https', (string)ical_url_error('file:///etc/passwd', false));
    assert_contains('http and https', (string)ical_url_error('ftp://example.com/a.ics', false));
    assert_contains('public internet', (string)ical_url_error('http://127.0.0.1/a.ics', false));
    assert_contains('public internet', (string)ical_url_error('http://10.1.2.3/a.ics', false));
    assert_contains('public internet', (string)ical_url_error('http://169.254.169.254/latest/meta-data', false));
    assert_contains('public internet', (string)ical_url_error('http://[::1]/a.ics', false));
    assert_contains('public internet', (string)ical_url_error('http://localhost/a.ics', false));
    assert_contains('user name', (string)ical_url_error('https://u:p@example.com/a.ics', false));
    assert_eq(null, ical_url_error('https://admin.booking.com/hotel/ical/1.ics', false));
    [$p, , $u1] = ic_fixture();
    [, $err] = ical_add_connection((int)$p['id'], $u1, 'airbnb', '', 'http://192.168.1.10/cal.ics');
    assert_contains('public internet', (string)$err);
}

/* ---------- Conflicts ---------- */

function test_ical_conflict_with_our_booking_is_not_overwritten_and_alerts(): void
{
    [$p, $rt, $u1] = ic_fixture();
    owner_of($p);
    $bid = make_booking($p, $rt, $u1, ic_day(10), ic_day(12));
    $url = 'https://www.airbnb.com/c.ics';
    ic_serve([$url => ic_airbnb([['res-1@airbnb.com', 11, 14, 'Reserved']])]);
    $c = ic_connect($p, $u1, 'airbnb', $url);
    $r = ical_sync_connection($c);
    assert_eq(1, $r['conflicts']);
    assert_eq([ic_day(10) => 'booked', ic_day(11) => 'booked', ic_day(12) => 'ota_block', ic_day(13) => 'ota_block'], ic_blocks($u1));
    assert_eq((string)$bid, (string)val('SELECT booking_id FROM availability_blocks WHERE unit_id = ? AND date = ?', [$u1, ic_day(11)]), 'our booking untouched');
    $x = row("SELECT * FROM ical_conflicts WHERE property_id = ? AND status = 'open'", [$p['id']]);
    assert_eq([(string)$bid, ic_day(11), ic_day(12)], [(string)$x['booking_id'], $x['date_from'], $x['date_to']]);
    assert_true((int)val("SELECT COUNT(*) FROM email_log WHERE template = 'ical_conflict'") >= 1, 'owner emailed');
    $mails = (int)val("SELECT COUNT(*) FROM email_log WHERE template = 'ical_conflict'");
    ical_sync_connection(ical_connection((int)$p['id'], (int)$c['id']));
    assert_eq($mails, (int)val("SELECT COUNT(*) FROM email_log WHERE template = 'ical_conflict'"), 'no repeat alert each sync');
    // Red alert on the dashboard.
    act_as(owner_of($p), $p);
    assert_contains('Possible double booking', http('GET', '/dashboard')['body']);
    assert_contains('Double-booking alert', http('GET', '/dashboard/channels')['body']);
    // OTA removes the reservation: conflict resolves.
    ic_serve([$url => ic_airbnb([])]);
    ical_sync_connection(ical_connection((int)$p['id'], (int)$c['id']));
    assert_eq(0, (int)val("SELECT COUNT(*) FROM ical_conflicts WHERE property_id = ? AND status = 'open'", [$p['id']]));
}

function test_ical_echo_of_our_own_booking_is_not_a_conflict(): void
{
    [$p, $rt, $u1] = ic_fixture();
    make_booking($p, $rt, $u1, ic_day(10), ic_day(13));
    $url = 'https://www.airbnb.com/e.ics';
    ic_serve([$url => ic_airbnb([['blk-7@airbnb.com', 10, 13, 'Airbnb (Not available)']])]);
    $r = ical_sync_connection(ic_connect($p, $u1, 'airbnb', $url));
    assert_eq(0, $r['conflicts']);
}

/* ---------- Availability ---------- */

function test_ical_availability_treats_ota_block_as_unavailable(): void
{
    [$p, $rt, $u1, $u2] = ic_fixture();
    ic_serve(['https://admin.booking.com/v.ics' => ic_booking_com([[10, 12]])]);
    ical_sync_connection(ic_connect($p, $u1, 'booking_com', 'https://admin.booking.com/v.ics'));
    $free = free_units_by_type((int)$p['id'], ic_day(11), ic_day(12));
    assert_eq([$u2], array_map(fn($u) => (int)$u['id'], $free[$rt]));
    $r = block_dates((int)$p['id'], [$u2], ic_day(11), ic_day(11), 'owner_block', null);
    assert_true($r['ok']);
    assert_eq([], free_units_by_type((int)$p['id'], ic_day(11), ic_day(12))[$rt] ?? []);
}

/* ---------- Export ---------- */

function test_ical_export_feed_is_valid_and_has_no_personal_data(): void
{
    [$p, $rt, $u1] = ic_fixture();
    $bid = make_booking($p, $rt, $u1, ic_day(5), ic_day(8));
    update_where('bookings', ['total' => '99999.00', 'guest_name' => 'Jane Secretguest'], 'id = ?', [$bid]);
    $ref = (string)val('SELECT reference FROM bookings WHERE id = ?', [$bid]);
    block_dates((int)$p['id'], [$u1], ic_day(20), ic_day(21), 'maintenance', 'Roof repair');
    make_booking($p, $rt, $u1, ic_day(30), ic_day(31), 'pending', date('Y-m-d H:i:s', time() + 600)); // live hold
    make_booking($p, $rt, $u1, ic_day(40), ic_day(41), 'pending', date('Y-m-d H:i:s', time() - 600)); // expired hold
    ic_serve([]);
    $c = ic_connect($p, $u1, 'airbnb', '');
    $res = http('GET', '/ical/' . $c['export_token'] . '.ics');
    assert_status(200, $res);
    assert_contains('text/calendar', $res['headers']['Content-Type']);
    assert_contains('max-age=300', $res['headers']['Cache-Control']);
    $ics = $res['body'];
    assert_true(str_starts_with($ics, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:"));
    assert_true(str_ends_with($ics, "END:VCALENDAR\r\n"));
    foreach (explode("\r\n", rtrim($ics, "\r\n")) as $line) assert_true(strlen($line) <= 75, 'lines are folded at 75 octets');
    assert_eq(3, substr_count($ics, 'BEGIN:VEVENT'), 'booking, maintenance, live hold; not the expired hold');
    assert_contains("UID:tdd-$ref@thedifferencedigital.com", $ics);
    assert_contains('DTSTART;VALUE=DATE:' . ic_ymd(5) . "\r\nDTEND;VALUE=DATE:" . ic_ymd(8), $ics);
    assert_eq(3, substr_count($ics, 'SUMMARY:Not available'));
    foreach (['Jane', 'Secretguest', '99999', 'guest', '@example.com', 'Roof', '+9477'] as $bad) assert_not_contains($bad, $ics);
    // Our own feed read back in creates nothing (loop prevention).
    $events = ical_parse($ics);
    assert_eq(3, count($events));
    foreach ($events as $e) assert_true(ical_own_uid($e['uid']));
}

function test_ical_export_includes_other_channels_but_not_the_same_one(): void
{
    [$p, , $u1] = ic_fixture();
    ic_serve(['https://admin.booking.com/o.ics' => ic_booking_com([[10, 12]])]);
    $bc = ic_connect($p, $u1, 'booking_com', 'https://admin.booking.com/o.ics');
    $ab = ic_connect($p, $u1, 'airbnb', '');
    ical_sync_connection($bc);
    assert_contains('DTSTART;VALUE=DATE:' . ic_ymd(10), ical_export($ab), 'Airbnb hears about Booking.com dates');
    assert_not_contains('BEGIN:VEVENT', ical_export($bc), 'Booking.com is not sent its own dates back');
    q('UPDATE properties SET ical_export_other_channels = 0 WHERE id = ?', [$p['id']]);
    assert_not_contains('BEGIN:VEVENT', ical_export($ab), 'setting off');
}

function test_ical_export_token_security_and_regeneration(): void
{
    [$p, , $u1] = ic_fixture();
    ic_serve([]);
    $c = ic_connect($p, $u1, 'airbnb', '');
    assert_eq(48, strlen($c['export_token']));
    assert_status(404, http('GET', '/ical/' . str_repeat('a', 48) . '.ics'));
    assert_status(404, http('GET', '/ical/' . $c['id'] . '.ics'));
    $old = $c['export_token'];
    act_as(owner_of($p), $p);
    http('POST', '/dashboard/channels', ['do' => 'token', 'connection_id' => (string)$c['id']]);
    $new = (string)val('SELECT export_token FROM calendar_connections WHERE id = ?', [$c['id']]);
    assert_true($new !== $old);
    assert_status(404, http('GET', "/ical/$old.ics"));
    assert_status(200, http('GET', "/ical/$new.ics"));
    assert_eq(1, (int)val("SELECT COUNT(*) FROM activity_logs WHERE action = 'ical.token_regenerated'"));
}

/* ---------- Convert + reports + billing ---------- */

function test_ical_convert_block_to_ota_booking_counts_in_reports_not_commission(): void
{
    $plan = insert('plans', ['name' => 'Commission', 'billing_type' => 'commission', 'commission_percent' => '10.00', 'commission_base' => 'excl_tax', 'commission_sources' => 'website,manual', 'created_at' => now(), 'updated_at' => now()]);
    [$p, $rt, $u1] = ic_fixture(['plan_id' => $plan]);
    ic_serve(['https://www.airbnb.com/v.ics' => ic_airbnb([['res-9@airbnb.com', 3, 5, 'Reserved']])]);
    ical_sync_connection(ic_connect($p, $u1, 'airbnb', 'https://www.airbnb.com/v.ics'));
    $ev = row('SELECT * FROM external_events WHERE property_id = ?', [$p['id']]);
    act_as(owner_of($p), $p);
    $res = http('POST', '/dashboard/channels/events/' . $ev['id'], ['guest_name' => 'Ana Silva', 'total' => '40000.00', 'adults' => '2']);
    assert_eq(302, $res['status']);
    $b = row("SELECT * FROM bookings WHERE property_id = ? AND source = 'ota'", [$p['id']]);
    assert_eq(['airbnb', 'confirmed', '40000.00', 'paid', ic_day(3), ic_day(5)], [$b['ota_channel'], $b['status'], $b['total'], $b['payment_status'], $b['check_in'], $b['check_out']]);
    assert_eq([ic_day(3) => 'booked', ic_day(4) => 'booked'], ic_blocks($u1));
    assert_eq((string)$b['id'], (string)val('SELECT booking_id FROM external_events WHERE id = ?', [$ev['id']]));
    assert_eq('OTA · Airbnb', booking_source_label($b));
    // A later sync doesn't put the OTA block back or call it a conflict.
    ical_sync_connection(row('SELECT * FROM calendar_connections WHERE property_id = ?', [$p['id']]));
    assert_eq([ic_day(3) => 'booked', ic_day(4) => 'booked'], ic_blocks($u1));
    assert_eq(0, (int)val('SELECT COUNT(*) FROM ical_conflicts WHERE property_id = ?', [$p['id']]));
    // Reports: revenue + source; billing: no commission on OTA.
    $r = report_data(row('SELECT * FROM properties WHERE id = ?', [$p['id']]), ic_day(0), ic_day(10));
    assert_eq(4000000.0, round($r['kpi']['room_revenue']));
    assert_true(isset($r['by']['source']['OTA · Airbnb']));
    $month = substr($b['check_out'], 0, 7);
    $st = generate_statement(row('SELECT * FROM properties WHERE id = ?', [$p['id']]), $month);
    assert_eq(0, (int)val("SELECT COUNT(*) FROM statement_lines WHERE statement_id = ? AND booking_id = ?", [$st['id'], $b['id']]));
    assert_eq(1, (int)val("SELECT COUNT(*) FROM activity_logs WHERE action = 'ical.converted'"));
}

function test_ical_plain_ota_blocks_count_as_occupied_without_revenue(): void
{
    [$p, , $u1] = ic_fixture();
    ic_serve(['https://admin.booking.com/r.ics' => ic_booking_com([[2, 4]])]);
    ical_sync_connection(ic_connect($p, $u1, 'booking_com', 'https://admin.booking.com/r.ics'));
    $pp = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    $r = report_data($pp, ic_day(2), ic_day(3));
    assert_eq(2, $r['kpi']['occupied_nights']);
    assert_eq(2, $r['kpi']['ota_nights']);
    assert_eq(0.0, (float)$r['kpi']['room_revenue']);
    assert_eq(50.0, round($r['kpi']['occupancy'], 1), '2 of 4 room-nights');
    q('UPDATE properties SET report_ota_blocks_occupied = 0 WHERE id = ?', [$p['id']]);
    stats_rebuild((int)$p['id'], ic_day(2), ic_day(4));
    $r = report_data(row('SELECT * FROM properties WHERE id = ?', [$p['id']]), ic_day(2), ic_day(3));
    assert_eq(0, $r['kpi']['occupied_nights']);
}

/* ---------- Dashboard + tenancy ---------- */

function test_ical_channels_page_add_and_sync(): void
{
    [$p, , $u1] = ic_fixture();
    ic_serve(['https://admin.booking.com/d.ics' => ic_booking_com([[10, 11]])]);
    act_as(owner_of($p), $p);
    $page = http('GET', '/dashboard/channels')['body'];
    assert_contains('iCal is not instant', $page);
    assert_contains('Booking.com', $page);
    assert_contains('Airbnb', $page);
    $res = http('POST', '/dashboard/channels', ['do' => 'add', 'unit_id' => (string)$u1, 'channel' => 'booking_com', 'import_url' => 'https://admin.booking.com/d.ics']);
    assert_eq(302, $res['status']);
    assert_eq([ic_day(10) => 'ota_block'], ic_blocks($u1));
    $c = row('SELECT * FROM calendar_connections WHERE property_id = ?', [$p['id']]);
    $page = http('GET', '/dashboard/channels')['body'];
    assert_contains(ical_export_url($c), $page);
    assert_not_contains('admin.booking.com/d.ics', $page, 'import URL is never shown back');
    assert_eq(302, http('POST', '/dashboard/channels', ['do' => 'sync', 'connection_id' => (string)$c['id']])['status']);
    // Calendar shows the OTA colour.
    assert_contains('c-ota_block', http('GET', '/dashboard/calendar?start=' . ic_day(9))['body']);
}

function test_ical_tenant_isolation(): void
{
    [$a, , $uA] = ic_fixture();
    ic_serve(['https://admin.booking.com/t.ics' => ic_booking_com([[10, 11]])]);
    $cA = ic_connect($a, $uA, 'booking_com', 'https://admin.booking.com/t.ics');
    ical_sync_connection($cA);
    $evA = (int)val('SELECT id FROM external_events WHERE property_id = ?', [$a['id']]);
    $b = make_property(['slug' => 'other-ical', 'code' => 'OIC']);
    $rtB = make_room_type($b, 'B room');
    $uB = make_unit($b, $rtB, 'B1');
    act_as(owner_of($b), $b);
    assert_not_contains($cA['export_token'], http('GET', '/dashboard/channels')['body']);
    foreach (['sync', 'token', 'pause', 'delete'] as $do) http('POST', '/dashboard/channels', ['do' => $do, 'connection_id' => (string)$cA['id']]);
    $still = ical_connection((int)$a['id'], (int)$cA['id']);
    assert_eq([$cA['export_token'], 1], [$still['export_token'], (int)$still['is_active']]);
    assert_status(404, http('GET', '/dashboard/channels/events/' . $evA));
    assert_status(404, http('POST', '/dashboard/channels/events/' . $evA, ['guest_name' => 'X', 'total' => '1.00']));
    // B can't attach a connection to A's unit.
    http('POST', '/dashboard/channels', ['do' => 'add', 'unit_id' => (string)$uA, 'channel' => 'airbnb', 'import_url' => '']);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM calendar_connections WHERE property_id = ?', [$b['id']]));
    assert_eq(1, count(ic_blocks($uA)));
}
