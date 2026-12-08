<?php
declare(strict_types=1);

// OTA calendar sync over iCal (RFC 5545). One connection = one unit + one channel.
// Import: the OTA's feed → external_events → availability_blocks rows with reason 'ota_block'.
// Export: /ical/{export_token}.ics → our bookings, holds, owner blocks, maintenance (and other channels' imports).
// iCal carries dates only: no prices, no guest details, both ways.

const ICAL_CHANNELS = ['booking_com' => 'Booking.com', 'airbnb' => 'Airbnb', 'agoda' => 'Agoda', 'expedia' => 'Expedia', 'vrbo' => 'Vrbo', 'other' => 'Other'];
const ICAL_MAX_BYTES = 2 * 1024 * 1024;
const ICAL_TIMEOUT = 20;
const ICAL_ALERT_AFTER_FAILS = 3;
const ICAL_UID_DOMAIN = 'thedifferencedigital.com';
const ICAL_PAST_DAYS = 30;     // nights kept/exported before today
const ICAL_FUTURE_DAYS = 730;  // nights imported/exported after today
const ICAL_MAX_EVENT_NIGHTS = 366;

function ical_channel_label(?string $c): string { return ICAL_CHANNELS[$c] ?? 'OTA'; }
function ical_url_context(int $pid): string { return "ical:import:$pid"; }
function ical_export_url(array $conn): string { return app_url('/ical/' . $conn['export_token'] . '.ics'); }
function ical_import_url(array $conn): ?string { return decrypt_secret($conn['import_url'] ?? null, ical_url_context((int)$conn['property_id'])); }
function ical_own_uid(string $uid): bool { return (bool)preg_match('/^tdd-[A-Za-z0-9-]+@' . preg_quote(ICAL_UID_DOMAIN, '/') . '$/i', trim($uid)); }

/* ---------------- Parsing ---------------- */

/**
 * Parses an iCal document. Returns a list of ['uid', 'start', 'end' (exclusive, Y-m-d), 'summary', 'raw'].
 * DATE and DATE-TIME (UTC "Z", TZID= or floating) are turned into dates in $tz. DTEND is exclusive; a missing DTEND
 * uses DURATION, else one night. Cancelled events and events without a UID or start are skipped.
 */
function ical_parse(string $text, string $tz = 'Asia/Colombo'): array
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = (string)preg_replace("/\n[ \t]/", '', $text); // unfold
    try { $zone = new DateTimeZone($tz); } catch (Throwable) { $zone = new DateTimeZone('Asia/Colombo'); }
    $out = [];
    $cur = null;
    $raw = [];
    foreach (explode("\n", $text) as $line) {
        if ($line === '') continue;
        $u = strtoupper($line);
        if ($u === 'BEGIN:VEVENT') { $cur = []; $raw = []; continue; }
        if ($cur === null) continue;
        if ($u === 'END:VEVENT') {
            $ev = ical_event($cur, $zone);
            if ($ev) { $ev['raw'] = mb_substr(implode("\n", $raw), 0, 4000); $out[] = $ev; }
            $cur = null;
            continue;
        }
        $raw[] = $line;
        $pos = strpos($line, ':');
        if ($pos === false) continue;
        $left = substr($line, 0, $pos);
        $value = substr($line, $pos + 1);
        $parts = explode(';', $left);
        $name = strtoupper(array_shift($parts));
        $params = [];
        foreach ($parts as $pp) if (str_contains($pp, '=')) { [$k, $v] = explode('=', $pp, 2); $params[strtoupper($k)] = trim($v, '"'); }
        if (!isset($cur[$name])) $cur[$name] = ['value' => $value, 'params' => $params];
    }
    return $out;
}

function ical_unescape(string $s): string
{
    return strtr($s, ['\\n' => ' ', '\\N' => ' ', '\\,' => ',', '\\;' => ';', '\\\\' => '\\']);
}

function ical_event(array $p, DateTimeZone $zone): ?array
{
    $uid = trim($p['UID']['value'] ?? '');
    if ($uid === '' || !isset($p['DTSTART'])) return null;
    if (strtoupper(trim($p['STATUS']['value'] ?? '')) === 'CANCELLED') return null;
    $start = ical_date($p['DTSTART'], $zone);
    if (!$start) return null;
    $end = isset($p['DTEND']) ? ical_date($p['DTEND'], $zone) : null;
    if (!$end && isset($p['DURATION'])) {
        try { $end = (new DateTimeImmutable($start))->add(new DateInterval(ltrim(trim($p['DURATION']['value']), '+')))->format('Y-m-d'); } catch (Throwable) { $end = null; }
    }
    if (!$end || $end <= $start) $end = add_days($start, 1);
    return ['uid' => mb_substr($uid, 0, 255), 'start' => $start, 'end' => $end, 'summary' => mb_substr(ical_unescape(trim($p['SUMMARY']['value'] ?? '')), 0, 255)];
}

// A DTSTART/DTEND property → 'Y-m-d' in the property's timezone, or null.
function ical_date(array $prop, DateTimeZone $zone): ?string
{
    $v = strtoupper(trim($prop['value']));
    if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $v, $m)) return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? "$m[1]-$m[2]-$m[3]" : null;
    if (!preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})?(Z)?$/', $v, $m)) return null;
    $src = $zone;
    if (!empty($m[7])) $src = new DateTimeZone('UTC');
    elseif (!empty($prop['params']['TZID'])) { try { $src = new DateTimeZone($prop['params']['TZID']); } catch (Throwable) { $src = $zone; } }
    try {
        $dt = new DateTimeImmutable("$m[1]-$m[2]-$m[3] $m[4]:$m[5]:" . ($m[6] ?: '00'), $src);
    } catch (Throwable) { return null; }
    return $dt->setTimezone($zone)->format('Y-m-d');
}

/* ---------------- Fetching (with SSRF guard) ---------------- */

// Why a URL may not be fetched, or null when it's fine. With $resolve, every IP the host resolves to must be public.
function ical_url_error(string $url, bool $resolve = true): ?string
{
    $parts = parse_url(trim($url));
    if ($parts && !empty($parts['scheme']) && !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) return 'Only http and https calendar links work.';
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) return 'Paste the full calendar link, starting with https://';
    if (isset($parts['user']) || isset($parts['pass'])) return 'Calendar links with a user name or password are not allowed.';
    if (isset($parts['port']) && !in_array((int)$parts['port'], [80, 443, 8080, 8443], true)) return 'That calendar link uses a port we can\'t reach.';
    $host = strtolower(trim($parts['host'], '[]'));
    if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) return 'That address is not on the public internet.';
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($resolve ? ical_resolve($host) : []);
    if (filter_var($host, FILTER_VALIDATE_IP) === false && $resolve && !$ips) return 'We couldn\'t find that website. Check the link.';
    foreach ($ips as $ip) if (!ical_public_ip($ip)) return 'That address is not on the public internet.';
    return null;
}

function ical_public_ip(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
        && !preg_match('/^(0\.|100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|169\.254\.|::ffff:)/i', $ip);
}

function ical_resolve(string $host): array
{
    $ips = [];
    foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $r) $ips[] = $r['ip'] ?? $r['ipv6'] ?? null;
    if (!$ips) { $v4 = @gethostbynamel($host); if ($v4) $ips = $v4; }
    return array_values(array_filter(array_unique($ips)));
}

/** Downloads a feed. Returns the body or throws RuntimeException with a message safe to show the owner (never the URL). */
function ical_fetch(string $url): string
{
    if (isset($GLOBALS['__http_fake'])) {
        if ($e = ical_url_error($url, false)) throw new RuntimeException($e);
        $r = ($GLOBALS['__http_fake'])('GET', $url, null, []);
        if ((int)$r['status'] !== 200) throw new RuntimeException('The calendar link answered with HTTP ' . (int)$r['status'] . '.');
        if (strlen($r['body']) > ICAL_MAX_BYTES) throw new RuntimeException('The calendar is larger than 2 MB.');
        return $r['body'];
    }
    for ($hop = 0; $hop < 4; $hop++) {
        if ($e = ical_url_error($url)) throw new RuntimeException($e);
        $parts = parse_url($url);
        $host = strtolower(trim($parts['host'], '[]'));
        $port = (int)($parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80));
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : ical_resolve($host)[0];
        $body = '';
        $tooBig = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false, CURLOPT_TIMEOUT => ICAL_TIMEOUT, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_HEADER => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'TDD-Booking-iCal/1.0',
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? "[$ip]" : $ip)], // pin the checked IP (no DNS rebinding)
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body, &$tooBig) {
                $body .= $chunk;
                if (strlen($body) > ICAL_MAX_BYTES) { $tooBig = true; return 0; }
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $redirect = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($tooBig) throw new RuntimeException('The calendar is larger than 2 MB.');
        if ($ok === false) throw new RuntimeException($errno === CURLE_OPERATION_TIMEDOUT ? 'The calendar link took longer than 20 seconds to answer.' : 'We couldn\'t reach the calendar link.');
        if ($status >= 300 && $status < 400 && $redirect !== '') { $url = $redirect; continue; }
        if ($status !== 200) throw new RuntimeException("The calendar link answered with HTTP $status.");
        return $body;
    }
    throw new RuntimeException('The calendar link redirected too many times.');
}

/* ---------------- Import ---------------- */

function ical_connection(int $pid, int $id): ?array
{
    return row('SELECT * FROM calendar_connections WHERE id = ? AND property_id = ?', [$id, $pid]);
}

/**
 * Fetches and imports one connection. On error the last good events stay, the connection is marked as errored,
 * and owners + super admins are emailed on the third failure in a row. Returns ['ok', 'error', 'events', 'conflicts'].
 */
function ical_sync_connection(array $conn): array
{
    $pid = (int)$conn['property_id'];
    $p = row('SELECT * FROM properties WHERE id = ?', [$pid]);
    try {
        $url = ical_import_url($conn);
        if (!$url) throw new RuntimeException('No calendar link saved.');
        $body = ical_fetch($url);
        if (!preg_match('/BEGIN:VCALENDAR/i', $body)) throw new RuntimeException('That link did not return an iCal calendar.');
        $events = ical_parse($body, $p['timezone'] ?: 'Asia/Colombo');
    } catch (Throwable $e) {
        $msg = mb_substr($e instanceof RuntimeException ? $e->getMessage() : 'Unexpected error while reading the calendar.', 0, 255);
        $fails = (int)$conn['fail_count'] + 1;
        q("UPDATE calendar_connections SET last_import_at = ?, last_import_status = 'error', last_error = ?, fail_count = ?, updated_at = ? WHERE id = ? AND property_id = ?",
            [now(), $msg, $fails, now(), $conn['id'], $pid]);
        log_activity('ical.import_failed', ['property_id' => $pid, 'entity_type' => 'calendar_connection', 'entity_id' => (int)$conn['id'], 'meta' => ['error' => $msg, 'fails' => $fails]]);
        if ($fails === ICAL_ALERT_AFTER_FAILS) ical_alert_failures($p, $conn, $msg);
        return ['ok' => false, 'error' => $msg, 'events' => 0, 'conflicts' => 0];
    }

    $today = property_today($p);
    $minEnd = add_days($today, -ICAL_PAST_DAYS);
    $seen = [];
    $kept = 0;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        row('SELECT id FROM properties WHERE id = ? FOR UPDATE', [$pid]);
        $before = rows('SELECT start_date, end_date FROM external_events WHERE property_id = ? AND connection_id = ?', [$pid, $conn['id']]);
        $up = $pdo->prepare('INSERT INTO external_events (property_id, connection_id, unit_id, uid, start_date, end_date, summary, raw, last_seen_at, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE start_date = VALUES(start_date), end_date = VALUES(end_date), summary = VALUES(summary),
            raw = VALUES(raw), last_seen_at = VALUES(last_seen_at), unit_id = VALUES(unit_id)');
        foreach ($events as $ev) {
            if (ical_own_uid($ev['uid'])) continue;   // our own export coming back: ignore (loop prevention)
            if ($ev['end'] <= $minEnd) continue;      // long past
            if (isset($seen[$ev['uid']])) continue;
            $seen[$ev['uid']] = true;
            $up->execute([$pid, $conn['id'], $conn['unit_id'], $ev['uid'], $ev['start'], $ev['end'], $ev['summary'] ?: null, $ev['raw'], now(), now()]);
            $kept++;
        }
        // Events that disappeared from the feed: remove them (their blocks go with the rebuild below).
        $old = rows('SELECT id, uid, start_date, end_date FROM external_events WHERE property_id = ? AND connection_id = ?', [$pid, $conn['id']]);
        $span = array_merge(array_column($old, 'start_date'), array_column($old, 'end_date'), array_column($before, 'start_date'), array_column($before, 'end_date'));
        $gone = array_filter($old, fn($e) => !isset($seen[$e['uid']]));
        foreach ($gone as $e) {
            q('UPDATE availability_blocks SET external_event_id = NULL WHERE property_id = ? AND external_event_id = ? AND reason <> \'ota_block\'', [$pid, $e['id']]);
            q("DELETE FROM availability_blocks WHERE property_id = ? AND external_event_id = ? AND reason = 'ota_block'", [$pid, $e['id']]);
            q('DELETE FROM external_events WHERE property_id = ? AND id = ?', [$pid, $e['id']]);
        }
        $conflicts = ical_rebuild_unit($pid, (int)$conn['unit_id']);
        q("UPDATE calendar_connections SET last_import_at = ?, last_success_at = ?, last_import_status = 'ok', last_error = NULL, fail_count = 0, events_count = ?, updated_at = ?
            WHERE id = ? AND property_id = ?", [now(), now(), $kept, now(), $conn['id'], $pid]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    foreach ($conflicts['new'] as $c) ical_alert_conflict($p, $conn, $c);
    log_activity('ical.imported', ['property_id' => $pid, 'entity_type' => 'calendar_connection', 'entity_id' => (int)$conn['id'],
        'meta' => ['events' => $kept, 'removed' => count($gone), 'new_conflicts' => count($conflicts['new'])]]);
    // Stats only for the nights any event (old or new) touched.
    if ($span) stats_rebuild($pid, max(min($span), $minEnd), min(max($span), add_days($today, ICAL_FUTURE_DAYS)));
    return ['ok' => true, 'error' => null, 'events' => $kept, 'conflicts' => count($conflicts['new'])];
}

// Units whose availability is tied to this one: itself, plus every unit when it is (or belongs with) a whole-property room type.
function ical_related_units(int $pid, int $unitId): array
{
    $all = rows('SELECT u.id, rt.includes_all_rooms FROM units u JOIN room_types rt ON rt.id = u.room_type_id AND rt.property_id = u.property_id WHERE u.property_id = ?', [$pid]);
    $whole = (bool)array_filter($all, fn($u) => (int)$u['id'] === $unitId && $u['includes_all_rooms']);
    $ids = [$unitId];
    foreach ($all as $u) if ((int)$u['id'] !== $unitId && ($whole || $u['includes_all_rooms'])) $ids[] = (int)$u['id'];
    return $ids;
}

/**
 * Rewrites the ota_block rows of one unit from the events of its active connections. Must run inside a transaction.
 * Nights that are free get an ota_block row; owner blocks and maintenance stay as they are; nights booked or held by us
 * are never overwritten and become conflicts (unless the event is just the OTA echoing our own booking back).
 * Returns ['new' => [conflict rows created now]].
 */
function ical_rebuild_unit(int $pid, int $unitId): array
{
    $p = row('SELECT * FROM properties WHERE id = ?', [$pid]);
    $today = property_today($p);
    $lo = add_days($today, -ICAL_PAST_DAYS);
    $hi = add_days($today, ICAL_FUTURE_DAYS);
    q("DELETE FROM availability_blocks WHERE property_id = ? AND unit_id = ? AND reason = 'ota_block'", [$pid, $unitId]);
    q("DELETE FROM availability_blocks WHERE property_id = ? AND unit_id = ? AND reason = 'booking_hold' AND hold_expires_at IS NOT NULL AND hold_expires_at <= ?", [$pid, $unitId, now()]);

    $taken = [];
    foreach (rows('SELECT date, reason FROM availability_blocks WHERE property_id = ? AND unit_id = ? AND date >= ? AND date < ?', [$pid, $unitId, $lo, $hi]) as $r) $taken[$r['date']] = $r['reason'];
    $related = ical_related_units($pid, $unitId);
    $in = implode(',', array_fill(0, count($related), '?'));
    $ours = []; // date => [booking ids] (booked or live hold, on this unit or a tied unit)
    foreach (rows("SELECT date, booking_id FROM availability_blocks WHERE property_id = ? AND unit_id IN ($in) AND date >= ? AND date < ? AND booking_id IS NOT NULL
        AND (reason = 'booked' OR (reason = 'booking_hold' AND (hold_expires_at IS NULL OR hold_expires_at > ?)))", [$pid, ...$related, $lo, $hi, now()]) as $r) {
        $ours[$r['date']][(int)$r['booking_id']] = true;
    }

    $events = rows("SELECT e.*, c.channel FROM external_events e JOIN calendar_connections c ON c.id = e.connection_id AND c.property_id = e.property_id
        WHERE e.property_id = ? AND e.unit_id = ? AND c.is_active = 1 AND e.booking_id IS NULL AND e.end_date > ? AND e.start_date < ? ORDER BY e.start_date, e.id", [$pid, $unitId, $lo, $hi]);
    $ins = db()->prepare("INSERT INTO availability_blocks (property_id, unit_id, date, reason, external_event_id, note, created_at) VALUES (?, ?, ?, 'ota_block', ?, ?, ?)");
    $live = [];
    $new = [];
    foreach ($events as $ev) {
        $from = max($ev['start_date'], $lo);
        $to = min($ev['end_date'], $hi, add_days($ev['start_date'], ICAL_MAX_EVENT_NIGHTS));
        $clash = [];
        $note = mb_substr(ical_channel_label($ev['channel']) . ($ev['summary'] ? ': ' . $ev['summary'] : ''), 0, 255);
        foreach (date_range($from, $to) as $d) {
            if (isset($ours[$d])) { foreach ($ours[$d] as $bid => $_) $clash[$bid][] = $d; continue; }
            if (isset($taken[$d])) continue; // owner block, maintenance or another channel's block already closes it
            $ins->execute([$pid, $unitId, $d, $ev['id'], $note, now()]);
            $taken[$d] = 'ota_block';
        }
        foreach ($clash as $bid => $dates) {
            $b = row('SELECT id, reference, check_in, check_out FROM bookings WHERE id = ? AND property_id = ?', [$bid, $pid]);
            if (!$b || ical_is_echo($ev, $b)) continue;
            $live[] = [(int)$ev['id'], $bid];
            $exists = row('SELECT id, status FROM ical_conflicts WHERE property_id = ? AND external_event_id = ? AND booking_id = ?', [$pid, $ev['id'], $bid]);
            if ($exists && $exists['status'] === 'open') continue;
            if ($exists) {
                q("UPDATE ical_conflicts SET status = 'open', resolved_at = NULL, date_from = ?, date_to = ? WHERE id = ? AND property_id = ?", [min($dates), add_days(max($dates), 1), $exists['id'], $pid]);
                $id = (int)$exists['id'];
            } else {
                $id = insert('ical_conflicts', ['property_id' => $pid, 'connection_id' => $ev['connection_id'], 'external_event_id' => $ev['id'], 'unit_id' => $unitId,
                    'booking_id' => $bid, 'date_from' => min($dates), 'date_to' => add_days(max($dates), 1), 'status' => 'open', 'created_at' => now()]);
            }
            $new[] = row('SELECT * FROM ical_conflicts WHERE id = ?', [$id]) + ['event' => $ev, 'booking' => $b];
        }
    }
    // Conflicts that no longer exist (event moved/removed, booking cancelled) resolve themselves.
    foreach (rows("SELECT id, external_event_id, booking_id FROM ical_conflicts WHERE property_id = ? AND unit_id = ? AND status = 'open'", [$pid, $unitId]) as $c) {
        if (!in_array([(int)$c['external_event_id'], (int)$c['booking_id']], $live, true)) {
            q("UPDATE ical_conflicts SET status = 'resolved', resolved_at = ? WHERE id = ? AND property_id = ?", [now(), $c['id'], $pid]);
        }
    }
    return ['new' => $new];
}

/**
 * Many OTAs re-export the dates we sent them under their own UID ("Airbnb (Not available)", "CLOSED - Not available").
 * Such an event that lies entirely inside one of our bookings is our own booking coming back, not a double booking.
 * A real OTA reservation on our dates (e.g. Airbnb "Reserved") is still a conflict.
 */
function ical_is_echo(array $ev, array $b): bool
{
    $s = strtolower((string)$ev['summary']);
    $blockish = $s === '' || preg_match('/not available|unavailable|closed|blocked/', $s);
    return $blockish && $ev['start_date'] >= $b['check_in'] && $ev['end_date'] <= $b['check_out'];
}

function ical_alert_recipients(array $p): array
{
    $to = array_column(rows("SELECT DISTINCT u.email FROM users u LEFT JOIN property_users pu ON pu.user_id = u.id AND pu.property_id = ? AND pu.role = 'owner'
        WHERE u.is_super_admin = 1 OR pu.id IS NOT NULL", [$p['id']]), 'email');
    if ($c = property_contact_email($p)) $to[] = $c;
    return array_values(array_unique(array_map('strtolower', array_filter($to))));
}

function ical_alert_conflict(array $p, array $conn, array $c): void
{
    $b = row('SELECT * FROM bookings WHERE id = ? AND property_id = ?', [$c['booking_id'], $p['id']]);
    if (!$b) return;
    $unit = (string)val('SELECT name FROM units WHERE id = ? AND property_id = ?', [$c['unit_id'], $p['id']]);
    $why = ical_channel_label($conn['channel']) . " shows $unit as taken on " . nice_date($c['date_from']) . ' → ' . nice_date($c['date_to'])
        . ', but booking ' . $b['reference'] . ' already has those nights. We did not change your booking. Check both calendars and move or cancel one of them.';
    $html = with_lang('en', fn() => email_html($p, 'Calendar conflict', $why, $b, app_url('/dashboard/channels'), 'Open channels'));
    foreach (ical_alert_recipients($p) as $email) queue_email($p, $b, $email, 'ical_conflict', 'Calendar conflict — ' . $b['reference'], $html, ['from_name' => 'TDD Booking']);
    log_activity('ical.conflict', ['property_id' => (int)$p['id'], 'entity_type' => 'booking', 'entity_id' => (int)$b['id'],
        'meta' => ['reference' => $b['reference'], 'channel' => $conn['channel'], 'unit_id' => (int)$c['unit_id'], 'from' => $c['date_from'], 'to' => $c['date_to']]]);
}

function ical_alert_failures(array $p, array $conn, string $msg): void
{
    $unit = (string)val('SELECT name FROM units WHERE id = ? AND property_id = ?', [$conn['unit_id'], $p['id']]);
    $subject = 'Calendar sync is failing — ' . $p['name'];
    $html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#1b2a22"><h2 style="color:#0E4A2F">Calendar sync is failing</h2><p>'
        . h(ical_channel_label($conn['channel']) . ' calendar for ' . $unit . ' (' . $p['name'] . ') failed ' . ICAL_ALERT_AFTER_FAILS . ' times in a row: ' . $msg)
        . '</p><p>We are keeping the last dates we read successfully. Until this is fixed, new ' . h(ical_channel_label($conn['channel'])) . ' bookings will not block your booking page.</p>'
        . '<p><a href="' . h(app_url('/dashboard/channels')) . '">Open channels</a></p></div>';
    foreach (ical_alert_recipients($p) as $email) queue_email($p, null, $email, 'ical_failing', $subject, $html, ['from_name' => 'TDD Booking']);
}

/** Cron: every active connection whose last import is older than $minutes. Returns [checked, failed]. */
function ical_sync_due(int $minutes = 15, int $limit = 200): array
{
    $cut = date('Y-m-d H:i:s', time() - $minutes * 60 + 30);
    $list = rows("SELECT c.* FROM calendar_connections c JOIN properties p ON p.id = c.property_id WHERE c.is_active = 1 AND c.import_url IS NOT NULL
        AND (c.last_import_at IS NULL OR c.last_import_at < ?) ORDER BY c.last_import_at IS NOT NULL, c.last_import_at LIMIT $limit", [$cut]);
    $n = $failed = 0;
    foreach ($list as $c) {
        $n++;
        try { if (!ical_sync_connection($c)['ok']) $failed++; } catch (Throwable $e) { $failed++; error_log('ical sync ' . $c['id'] . ': ' . $e->getMessage()); }
    }
    return [$n, $failed];
}

/* ---------------- Connections ---------------- */

function ical_new_token(): string { return random_token(24); }

/** Adds a connection. Returns [id, error]. The import URL is optional (export-only connections are fine). */
function ical_add_connection(int $pid, int $unitId, string $channel, string $name, string $url): array
{
    if (!isset(ICAL_CHANNELS[$channel])) return [null, 'Choose a channel.'];
    if (!val('SELECT id FROM units WHERE id = ? AND property_id = ?', [$unitId, $pid])) return [null, 'Choose a room.'];
    $url = trim($url);
    if ($url !== '' && ($e = ical_url_error($url, !isset($GLOBALS['__http_fake'])))) return [null, $e];
    if (val('SELECT id FROM calendar_connections WHERE property_id = ? AND unit_id = ? AND channel = ?', [$pid, $unitId, $channel]) && $channel !== 'other') {
        return [null, 'This room already has a ' . ICAL_CHANNELS[$channel] . ' connection. Edit that one instead.'];
    }
    $id = insert('calendar_connections', ['property_id' => $pid, 'unit_id' => $unitId, 'channel' => $channel,
        'name' => mb_substr(trim($name) ?: ICAL_CHANNELS[$channel], 0, 100), 'import_url' => $url !== '' ? encrypt_secret($url, ical_url_context($pid)) : null,
        'export_token' => ical_new_token(), 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    log_activity('ical.connection_added', ['property_id' => $pid, 'entity_type' => 'calendar_connection', 'entity_id' => $id, 'meta' => ['unit_id' => $unitId, 'channel' => $channel]]);
    return [$id, null];
}

function ical_update_url(array $conn, string $url): ?string
{
    $pid = (int)$conn['property_id'];
    $url = trim($url);
    if ($url !== '' && ($e = ical_url_error($url, !isset($GLOBALS['__http_fake'])))) return $e;
    q('UPDATE calendar_connections SET import_url = ?, fail_count = 0, updated_at = ? WHERE id = ? AND property_id = ?',
        [$url !== '' ? encrypt_secret($url, ical_url_context($pid)) : null, now(), $conn['id'], $pid]);
    log_activity('ical.connection_url_changed', ['property_id' => $pid, 'entity_type' => 'calendar_connection', 'entity_id' => (int)$conn['id']]);
    return null;
}

function ical_regenerate_token(array $conn): string
{
    $t = ical_new_token();
    q('UPDATE calendar_connections SET export_token = ?, updated_at = ? WHERE id = ? AND property_id = ?', [$t, now(), $conn['id'], $conn['property_id']]);
    log_activity('ical.token_regenerated', ['property_id' => (int)$conn['property_id'], 'entity_type' => 'calendar_connection', 'entity_id' => (int)$conn['id']]);
    return $t;
}

function ical_set_active(array $conn, bool $on): void
{
    $pid = (int)$conn['property_id'];
    db()->beginTransaction();
    try {
        q('UPDATE calendar_connections SET is_active = ?, updated_at = ? WHERE id = ? AND property_id = ?', [$on ? 1 : 0, now(), $conn['id'], $pid]);
        ical_rebuild_unit($pid, (int)$conn['unit_id']);
        db()->commit();
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
    log_activity($on ? 'ical.connection_resumed' : 'ical.connection_paused', ['property_id' => $pid, 'entity_type' => 'calendar_connection', 'entity_id' => (int)$conn['id']]);
    stats_rebuild($pid, add_days(date('Y-m-d'), -ICAL_PAST_DAYS), add_days(date('Y-m-d'), ICAL_FUTURE_DAYS));
}

function ical_delete_connection(array $conn): void
{
    $pid = (int)$conn['property_id'];
    db()->beginTransaction();
    try {
        $ids = array_map('intval', array_column(rows('SELECT id FROM external_events WHERE property_id = ? AND connection_id = ?', [$pid, $conn['id']]), 'id'));
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            q("DELETE FROM availability_blocks WHERE property_id = ? AND reason = 'ota_block' AND external_event_id IN ($in)", [$pid, ...$ids]);
            q("UPDATE availability_blocks SET external_event_id = NULL WHERE property_id = ? AND external_event_id IN ($in)", [$pid, ...$ids]);
            q("DELETE FROM ical_conflicts WHERE property_id = ? AND external_event_id IN ($in)", [$pid, ...$ids]);
            q('DELETE FROM external_events WHERE property_id = ? AND connection_id = ?', [$pid, $conn['id']]);
        }
        q('DELETE FROM calendar_connections WHERE id = ? AND property_id = ?', [$conn['id'], $pid]);
        ical_rebuild_unit($pid, (int)$conn['unit_id']);
        db()->commit();
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
    log_activity('ical.connection_deleted', ['property_id' => $pid, 'entity_type' => 'calendar_connection', 'entity_id' => (int)$conn['id'], 'meta' => ['channel' => $conn['channel']]]);
    stats_rebuild($pid, add_days(date('Y-m-d'), -ICAL_PAST_DAYS), add_days(date('Y-m-d'), ICAL_FUTURE_DAYS));
}

/* ---------------- Convert an OTA block into a booking ---------------- */

/**
 * Turns an imported OTA event into a confirmed booking (source 'ota', channel kept) so it counts in reports.
 * The guest paid the OTA, so it is recorded as paid; the price is what the owner enters. Returns [booking, error].
 */
function ical_convert_event(int $pid, int $eventId, string $guestName, string $total, int $adults = 2, int $children = 0, ?int $userId = null): array
{
    $guestName = trim($guestName);
    if ($guestName === '') return [null, 'Enter the guest\'s name.'];
    if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', trim($total))) return [null, 'Enter the price the guest paid, e.g. 45000.00'];
    $adults = max(1, min(50, $adults));
    $children = max(0, min(50, $children));
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $p = row('SELECT * FROM properties WHERE id = ? FOR UPDATE', [$pid]);
        $ev = row('SELECT e.*, c.channel FROM external_events e JOIN calendar_connections c ON c.id = e.connection_id AND c.property_id = e.property_id WHERE e.id = ? AND e.property_id = ? FOR UPDATE', [$eventId, $pid]);
        if (!$ev) { $pdo->rollBack(); return [null, 'That OTA block no longer exists. Sync again and retry.']; }
        if ($ev['booking_id']) { $pdo->rollBack(); return [null, 'That OTA block is already a booking.']; }
        $unit = row('SELECT * FROM units WHERE id = ? AND property_id = ?', [$ev['unit_id'], $pid]);
        $nights = date_range($ev['start_date'], $ev['end_date']);
        $related = ical_related_units($pid, (int)$unit['id']);
        $in = implode(',', array_fill(0, count($related), '?'));
        $busy = (int)val("SELECT COUNT(*) FROM availability_blocks WHERE property_id = ? AND unit_id IN ($in) AND date >= ? AND date < ?
            AND (reason = 'booked' OR (reason = 'booking_hold' AND (hold_expires_at IS NULL OR hold_expires_at > ?)))", [$pid, ...$related, $ev['start_date'], $ev['end_date'], now()]);
        if ($busy) { $pdo->rollBack(); return [null, 'Some of these nights are already booked here. Resolve the conflict first.']; }
        $cents = to_cents(trim($total));
        $n = count($nights);
        $rates = [];
        foreach ($nights as $i => $d) $rates[$d] = from_cents(intdiv($cents, $n) + ($i === 0 ? $cents % $n : 0));
        $money = from_cents($cents);
        $commission = val('SELECT commission_percent FROM plans WHERE id = ?', [$p['plan_id'] ?? 0]);
        $bid = insert('bookings', [
            'property_id' => $pid, 'reference' => new_booking_reference($p), 'manage_token' => random_token(24),
            'source' => 'ota', 'ota_channel' => $ev['channel'], 'status' => 'confirmed', 'payment_status' => 'paid', 'payment_method' => 'ota',
            'check_in' => $ev['start_date'], 'check_out' => $ev['end_date'], 'nights' => $n, 'adults' => $adults, 'children' => $children, 'infants' => 0,
            'guest_name' => mb_substr($guestName, 0, 150), 'guest_email' => '', 'guest_phone' => '', 'lang' => 'en',
            'special_requests' => null, 'subtotal' => $money, 'service_charge' => '0.00', 'vat' => '0.00', 'taxes' => '0.00', 'discount' => '0.00', 'addons_total' => '0.00',
            'total' => $money, 'amount_paid' => $money, 'currency' => $p['currency'], 'deposit_due' => '0.00', 'balance_due' => '0.00',
            'commission_rate_snapshot' => $commission === false || $commission === null ? null : $commission,
            'price_breakdown' => e_json(['ota' => true, 'channel' => $ev['channel'], 'rooms_total' => $money, 'total' => $money]),
            'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        insert('booking_rooms', ['property_id' => $pid, 'booking_id' => $bid, 'room_type_id' => $unit['room_type_id'], 'unit_id' => $unit['id'],
            'nightly_rates' => e_json($rates), 'line_total' => $money, 'created_at' => now()]);
        q("DELETE FROM availability_blocks WHERE property_id = ? AND unit_id = ? AND date >= ? AND date < ? AND (reason = 'ota_block' OR reason = 'booking_hold')", [$pid, $unit['id'], $ev['start_date'], $ev['end_date']]);
        $ins = $pdo->prepare("INSERT INTO availability_blocks (property_id, unit_id, date, reason, booking_id, external_event_id, created_at) VALUES (?, ?, ?, 'booked', ?, ?, ?)
            ON DUPLICATE KEY UPDATE reason = 'booked', booking_id = VALUES(booking_id), external_event_id = VALUES(external_event_id), note = NULL");
        foreach ($nights as $d) $ins->execute([$pid, $unit['id'], $d, $bid, $ev['id'], now()]);
        q('UPDATE external_events SET booking_id = ? WHERE id = ? AND property_id = ?', [$bid, $ev['id'], $pid]);
        ical_rebuild_unit($pid, (int)$unit['id']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $b = row('SELECT * FROM bookings WHERE id = ? AND property_id = ?', [$bid, $pid]);
    log_activity('ical.converted', ['property_id' => $pid, 'user_id' => $userId, 'entity_type' => 'booking', 'entity_id' => $bid,
        'meta' => ['reference' => $b['reference'], 'channel' => $ev['channel'], 'event_id' => (int)$ev['id'], 'total' => $money]]);
    stats_rebuild($pid, $ev['start_date'], $ev['end_date']);
    return [$b, null];
}

/* ---------------- Export ---------------- */

/** The iCal feed for one connection (RFC 5545, all-day events, "Not available", no prices or guest details). */
function ical_export(array $conn): string
{
    $pid = (int)$conn['property_id'];
    $p = row('SELECT * FROM properties WHERE id = ?', [$pid]);
    $today = property_today($p);
    $related = ical_related_units($pid, (int)$conn['unit_id']);
    $in = implode(',', array_fill(0, count($related), '?'));
    $rows = rows("SELECT ab.id, ab.unit_id, ab.date, ab.reason, ab.booking_id, ab.external_event_id, b.reference, b.status AS bstatus, c.channel AS ev_channel
        FROM availability_blocks ab
        LEFT JOIN bookings b ON b.id = ab.booking_id AND b.property_id = ab.property_id
        LEFT JOIN external_events e ON e.id = ab.external_event_id AND e.property_id = ab.property_id
        LEFT JOIN calendar_connections c ON c.id = e.connection_id AND c.property_id = e.property_id
        WHERE ab.property_id = ? AND ab.unit_id IN ($in) AND ab.date >= ? AND ab.date < ?
        AND (ab.reason <> 'booking_hold' OR ab.hold_expires_at IS NULL OR ab.hold_expires_at > ?)
        ORDER BY ab.unit_id, ab.date", [$pid, ...$related, add_days($today, -ICAL_PAST_DAYS), add_days($today, ICAL_FUTURE_DAYS), now()]);
    $groups = [];
    foreach ($rows as $r) {
        if ($r['reason'] === 'ota_block') {
            if (!$p['ical_export_other_channels'] || $r['ev_channel'] === $conn['channel']) continue;
            $key = 'e' . $r['external_event_id'];
            $uid = 'e' . $r['external_event_id'];
        } elseif ($r['booking_id']) {
            if ($r['external_event_id'] && $r['ev_channel'] === $conn['channel']) continue; // converted from this channel: it already knows
            $key = 'b' . $r['booking_id'];
            $uid = $r['reference'] ?: 'k' . $r['booking_id'];
        } else {
            $key = 'u' . $r['unit_id'] . $r['reason'];
            $uid = 'b' . $r['id'];
        }
        $last = $groups[$key] ?? null;
        if ($last && end($last)['end'] === $r['date']) {
            $groups[$key][array_key_last($groups[$key])]['end'] = add_days($r['date'], 1);
        } else {
            $groups[$key][] = ['uid' => $uid, 'start' => $r['date'], 'end' => add_days($r['date'], 1)];
        }
    }
    $stamp = gmdate('Ymd\THis\Z');
    $out = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//The Difference Digital//TDD Booking//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
        'X-WR-CALNAME:' . ical_escape($p['name'] . ' · ' . (string)val('SELECT name FROM units WHERE id = ? AND property_id = ?', [$conn['unit_id'], $pid]))];
    $events = [];
    foreach ($groups as $list) foreach ($list as $g) $events[] = $g;
    usort($events, fn($a, $b) => [$a['start'], $a['uid']] <=> [$b['start'], $b['uid']]);
    $used = [];
    foreach ($events as $g) {
        $uid = 'tdd-' . preg_replace('/[^A-Za-z0-9-]/', '', $g['uid']);
        $used[$uid] = ($used[$uid] ?? 0) + 1;
        if ($used[$uid] > 1) $uid .= '-' . $used[$uid];
        array_push($out, 'BEGIN:VEVENT', 'UID:' . $uid . '@' . ICAL_UID_DOMAIN, 'DTSTAMP:' . $stamp,
            'DTSTART;VALUE=DATE:' . str_replace('-', '', $g['start']), 'DTEND;VALUE=DATE:' . str_replace('-', '', $g['end']),
            'SUMMARY:Not available', 'TRANSP:OPAQUE', 'END:VEVENT');
    }
    $out[] = 'END:VCALENDAR';
    return implode("\r\n", array_map('ical_fold', $out)) . "\r\n";
}

function ical_escape(string $s): string { return strtr($s, ['\\' => '\\\\', ';' => '\\;', ',' => '\\,', "\n" => '\\n', "\r" => '']); }

// Lines longer than 75 octets are folded (RFC 5545 §3.1), never inside a UTF-8 character.
function ical_fold(string $line): string
{
    if (strlen($line) <= 75) return $line;
    $out = '';
    $cur = '';
    foreach (mb_str_split($line) as $ch) {
        if (strlen($cur) + strlen($ch) > ($out === '' ? 75 : 74)) { $out .= ($out === '' ? '' : "\r\n ") . $cur; $cur = ''; }
        $cur .= $ch;
    }
    return $out . "\r\n " . $cur;
}
