<?php
declare(strict_types=1);

// Reporting service. Rules (Session 5):
// - Booking value = confirmed / checked-in / checked-out booking totals. Cancelled, expired, pending and conflicts never count.
//   No-shows follow properties.report_noshow_revenue: 'paid' (default, the amount paid only), 'total', or 'none'.
// - Room nights = nights × rooms. A whole-property room type (Entire Villa) sells every regular unit for that night.
// - Available room nights = active regular units × nights, minus maintenance blocks (and owner blocks if the setting is on).
// - Revenue by stay date (each night carries its own rate) or by booking date (whole booking on the day it was made).
// Amounts are summed in cents and rounded only when shown.

const REVENUE_STATUSES = ['confirmed', 'checked_in', 'checked_out'];
const REPORT_MODES = ['stay' => 'By stay date', 'booking' => 'By booking date'];

/**
 * Revenue rows of one booking: list of [room_type_id, date, cents (room revenue, before service charge and VAT), sold (room nights)].
 * Empty when the booking doesn't count. Price overrides scale the nightly rates to the agreed total.
 */
function booking_revenue_rows(array $b, array $p, ?array $rooms = null, ?array $types = null): array
{
    $noshow = $b['status'] === 'no_show' ? ($p['report_noshow_revenue'] ?? 'paid') : null;
    if (!in_array($b['status'], REVENUE_STATUSES, true) && $noshow !== 'total' && $noshow !== 'paid') return [];
    $pid = (int)$b['property_id'];
    $rooms ??= rows('SELECT * FROM booking_rooms WHERE property_id = ? AND booking_id = ? ORDER BY id', [$pid, $b['id']]);
    if (!$rooms) return [];
    if ($noshow === 'paid') {
        $paid = to_cents($b['amount_paid']);
        return $paid > 0 ? [[(int)$rooms[0]['room_type_id'], $b['check_in'], $paid, 0]] : [];
    }
    $types ??= report_room_types($pid);
    $regular = max(1, array_sum(array_map(fn($t) => $t['includes_all_rooms'] ? 0 : $t['units'], $types)));
    $pb = json_decode((string)($b['price_breakdown'] ?? ''), true) ?: [];
    $nights = date_range($b['check_in'], $b['check_out']);
    $n = max(1, count($nights));
    $out = [];
    $engine = 0;
    foreach ($rooms as $r) {
        $rates = json_decode((string)$r['nightly_rates'], true) ?: [];
        $extras = to_cents($r['extras_total'] ?? '0');
        foreach ($nights as $i => $d) {
            $c = to_cents($rates[$d] ?? '0') + intdiv($extras, $n) + ($i === 0 ? $extras % $n : 0);
            $engine += $c;
            $whole = !empty($types[(int)$r['room_type_id']]['includes_all_rooms']);
            $out[] = [(int)$r['room_type_id'], $d, $c, $whole ? $regular : 1];
        }
    }
    $f = 1.0;
    if (isset($pb['rooms_total']) && to_cents($pb['rooms_total']) > 0 && to_cents($pb['discount'] ?? '0') > 0) $f = (to_cents($pb['rooms_total']) - to_cents($pb['discount'])) / to_cents($pb['rooms_total']);
    if ($b['override_reason'] && isset($pb['engine_total']) && to_cents($pb['engine_total']) > 0) $f *= to_cents($b['total']) / to_cents($pb['engine_total']);
    if ($f != 1.0) {
        foreach ($out as &$row) $row[2] = $row[2] * $f;
        unset($row);
    }
    return $out;
}

// Room types of a property with their count of active units: [id => row + units].
function report_room_types(int $pid): array
{
    $out = [];
    foreach (rows("SELECT rt.id, rt.name, rt.includes_all_rooms, (SELECT COUNT(*) FROM units u WHERE u.property_id = rt.property_id AND u.room_type_id = rt.id AND u.status = 'active') AS units
        FROM room_types rt WHERE rt.property_id = ? ORDER BY rt.sort_order, rt.id", [$pid]) as $t) {
        $t['units'] = (int)$t['units'];
        $out[(int)$t['id']] = $t;
    }
    return $out;
}

/** Rebuilds stats_daily for nights [$from, $toExclusive). */
function stats_rebuild(int $pid, string $from, string $toExclusive): void
{
    if ($toExclusive <= $from) return;
    $p = row('SELECT * FROM properties WHERE id = ?', [$pid]);
    $types = report_room_types($pid);
    $dates = date_range($from, $toExclusive);
    $avail = $sold = $rev = $cnt = [];
    $unitType = [];
    foreach (rows("SELECT id, room_type_id, status FROM units WHERE property_id = ?", [$pid]) as $u) $unitType[(int)$u['id']] = (int)$u['room_type_id'];
    foreach ($types as $id => $t) foreach ($dates as $d) $avail[$id][$d] = $t['includes_all_rooms'] ? 0 : $t['units'];
    $reasons = $p['report_exclude_owner_blocks'] ? "'maintenance','owner_block'" : "'maintenance'";
    foreach (rows("SELECT ab.unit_id, ab.date FROM availability_blocks ab JOIN units u ON u.id = ab.unit_id AND u.property_id = ab.property_id
        WHERE ab.property_id = ? AND ab.date >= ? AND ab.date < ? AND ab.reason IN ($reasons) AND u.status = 'active'", [$pid, $from, $toExclusive]) as $bl) {
        $t = $unitType[(int)$bl['unit_id']] ?? 0;
        if (isset($avail[$t][$bl['date']]) && $avail[$t][$bl['date']] > 0) $avail[$t][$bl['date']]--;
    }
    // OTA blocks (not yet made into bookings) count as occupied nights without revenue, when the property says so.
    $ota = [];
    if (!empty($p['report_ota_blocks_occupied'])) {
        foreach (rows("SELECT ab.unit_id, ab.date FROM availability_blocks ab JOIN units u ON u.id = ab.unit_id AND u.property_id = ab.property_id
            WHERE ab.property_id = ? AND ab.date >= ? AND ab.date < ? AND ab.reason = 'ota_block' AND u.status = 'active'", [$pid, $from, $toExclusive]) as $bl) {
            $t = $unitType[(int)$bl['unit_id']] ?? 0;
            if (isset($avail[$t][$bl['date']])) $ota[$t][$bl['date']] = ($ota[$t][$bl['date']] ?? 0) + 1;
        }
    }
    $list = rows("SELECT * FROM bookings WHERE property_id = ? AND check_in < ? AND check_out > ? AND status IN ('confirmed','checked_in','checked_out','no_show')", [$pid, $toExclusive, $from]);
    foreach ($list as $b) {
        foreach (booking_revenue_rows($b, $p, null, $types) as [$t, $d, $c, $s]) {
            if ($d < $from || $d >= $toExclusive) continue;
            $sold[$t][$d] = ($sold[$t][$d] ?? 0) + $s;
            $rev[$t][$d] = ($rev[$t][$d] ?? 0) + $c;
        }
        if ($b['check_in'] >= $from && $b['check_in'] < $toExclusive) {
            $t = (int)val('SELECT room_type_id FROM booking_rooms WHERE property_id = ? AND booking_id = ? ORDER BY id LIMIT 1', [$pid, $b['id']]);
            $cnt[$t][$b['check_in']] = ($cnt[$t][$b['check_in']] ?? 0) + 1;
        }
    }
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        q('DELETE FROM stats_daily WHERE property_id = ? AND date >= ? AND date < ?', [$pid, $from, $toExclusive]);
        $ins = $pdo->prepare('INSERT INTO stats_daily (property_id, date, room_type_id, units_available, nights_sold, ota_nights, room_revenue, bookings_count, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $now = now();
        foreach (array_keys($types) as $t) foreach ($dates as $d) {
            $ins->execute([$pid, $d, $t, $avail[$t][$d], $sold[$t][$d] ?? 0, min($ota[$t][$d] ?? 0, max(0, $avail[$t][$d] - ($sold[$t][$d] ?? 0))), from_cents((int)round($rev[$t][$d] ?? 0)), $cnt[$t][$d] ?? 0, $now]);
        }
        if ($own) $pdo->commit();
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function stats_refresh_booking(array $b): void
{
    stats_rebuild((int)$b['property_id'], $b['check_in'], $b['check_out']);
    channel_note_change((int)$b['property_id'], 'availability', $b['check_in'], $b['check_out']);
}

// Nightly cron: the last 60 days and the next 400 for every active property.
function stats_rebuild_all(): int
{
    $n = 0;
    foreach (rows('SELECT * FROM properties') as $p) {
        $today = property_today($p);
        stats_rebuild((int)$p['id'], add_days($today, -60), add_days($today, 400));
        $n++;
    }
    return $n;
}

/**
 * Saves what is booked today for the next 365 nights, from stats_daily (rebuilt just before). Comparing these pictures later shows
 * how early bookings come in. Running again on the same day replaces that day's picture; older ones are never touched.
 */
function save_booking_pace(array $p): void
{
    $pid = (int)$p['id'];
    $today = property_today($p);
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        q('DELETE FROM booking_pace_daily WHERE property_id = ? AND taken_on = ?', [$pid, $today]);
        q('INSERT INTO booking_pace_daily (property_id, taken_on, stay_date, units_available, nights_sold, ota_nights, room_revenue, currency)
            SELECT property_id, ?, date, SUM(units_available), SUM(nights_sold), SUM(ota_nights), SUM(room_revenue), ? FROM stats_daily
            WHERE property_id = ? AND date >= ? AND date < ? GROUP BY property_id, date HAVING SUM(nights_sold) > 0 OR SUM(ota_nights) > 0 OR date = ?',
            [$today, $p['currency'], $pid, $today, add_days($today, 365), $today]);
        if ($own) $pdo->commit();
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function save_booking_pace_all(): int
{
    $list = rows("SELECT * FROM properties WHERE status = 'active' AND is_demo = 0 ORDER BY id");
    foreach ($list as $p) save_booking_pace($p);
    return count($list);
}

// Makes sure every night of the range has stats (fills gaps, e.g. old periods never rebuilt).
function stats_ensure(int $pid, string $from, string $toExclusive): void
{
    $days = count(date_range($from, $toExclusive));
    $have = (int)val('SELECT COUNT(DISTINCT date) FROM stats_daily WHERE property_id = ? AND date >= ? AND date < ?', [$pid, $from, $toExclusive]);
    if ($have < $days && val('SELECT 1 FROM room_types WHERE property_id = ? LIMIT 1', [$pid])) stats_rebuild($pid, $from, $toExclusive);
}

/** Date range from a preset or custom dates. Returns [from, to (inclusive), label]. */
function report_range(array $p, string $preset, string $from = '', string $to = ''): array
{
    $today = property_today($p);
    $m0 = substr($today, 0, 8) . '01';
    return match ($preset) {
        'last_month' => [date('Y-m-01', strtotime("$m0 -1 month")), date('Y-m-t', strtotime("$m0 -1 month")), 'Last month'],
        'this_year' => [substr($today, 0, 4) . '-01-01', substr($today, 0, 4) . '-12-31', 'This year'],
        'last_year' => [((int)substr($today, 0, 4) - 1) . '-01-01', ((int)substr($today, 0, 4) - 1) . '-12-31', 'Last year'],
        'next_30' => [$today, add_days($today, 29), 'Next 30 days'],
        'custom' => valid_date($from) && valid_date($to) && $from <= $to && count(date_range($from, add_days($to, 1))) <= 731
            ? [$from, $to, nice_date($from) . ' – ' . nice_date($to)] : [$m0, date('Y-m-t', strtotime($m0)), 'This month'],
        default => [$m0, date('Y-m-t', strtotime($m0)), 'This month'],
    };
}

function compare_range(string $from, string $to, string $how): ?array
{
    if ($how === 'year') return [date('Y-m-d', strtotime("$from -1 year")), date('Y-m-d', strtotime("$to -1 year"))];
    if ($how === 'previous') {
        $days = count(date_range($from, add_days($to, 1)));
        return [add_days($from, -$days), add_days($from, -1)];
    }
    return null;
}

/**
 * Everything the reports screen shows, for [$from, $to] inclusive. Money values are cents (floats); round when shown.
 */
function report_data(array $p, string $from, string $to, string $mode = 'stay'): array
{
    $pid = (int)$p['id'];
    $toEx = add_days($to, 1);
    stats_ensure($pid, $from, $toEx);
    $types = report_room_types($pid);
    $stats = rows('SELECT date, SUM(units_available) AS avail, SUM(nights_sold) AS sold, SUM(ota_nights) AS ota, SUM(room_revenue) AS rev FROM stats_daily
        WHERE property_id = ? AND date >= ? AND date < ? GROUP BY date ORDER BY date', [$pid, $from, $toEx]);
    $available = array_sum(array_map(fn($r) => (int)$r['avail'], $stats));
    $daily = [];
    foreach ($stats as $r) $daily[$r['date']] = ['avail' => (int)$r['avail'], 'sold' => (int)$r['sold'] + (int)$r['ota'], 'ota' => (int)$r['ota'], 'rev' => to_cents($r['rev'])];

    $list = $mode === 'booking'
        ? rows("SELECT * FROM bookings WHERE property_id = ? AND created_at >= ? AND created_at < ? AND status IN ('confirmed','checked_in','checked_out','no_show')", [$pid, $from . ' 00:00:00', $toEx . ' 00:00:00'])
        : rows("SELECT * FROM bookings WHERE property_id = ? AND check_in < ? AND check_out > ? AND status IN ('confirmed','checked_in','checked_out','no_show')", [$pid, $toEx, $from]);

    $k = ['room_revenue' => 0.0, 'sold' => 0, 'service_charge' => 0.0, 'vat' => 0.0, 'total' => 0.0, 'bookings' => 0, 'lead' => 0, 'los' => 0];
    $by = ['source' => [], 'room_type' => [], 'country' => [], 'payment_status' => []];
    $months = [];
    foreach ($list as $b) {
        $rows = booking_revenue_rows($b, $p, null, $types);
        if (!$rows) continue;
        $all = array_sum(array_column($rows, 2));
        $in = $mode === 'stay' ? array_values(array_filter($rows, fn($r) => $r[1] >= $from && $r[1] < $toEx)) : $rows;
        if (!$in) continue;
        $inC = array_sum(array_column($in, 2));
        $f = $all > 0 ? $inC / $all : count($in) / count($rows);
        $isNoShowPaid = $b['status'] === 'no_show' && ($p['report_noshow_revenue'] ?? 'paid') === 'paid';
        $total = $isNoShowPaid ? to_cents($b['amount_paid']) : to_cents($b['total']) * $f;
        $sc = $isNoShowPaid ? 0 : to_cents($b['service_charge']) * $f;
        $vat = $isNoShowPaid ? 0 : to_cents($b['vat']) * $f;
        $k['room_revenue'] += $inC;
        $k['sold'] += array_sum(array_column($in, 3));
        $k['service_charge'] += $sc;
        $k['vat'] += $vat;
        $k['total'] += $total;
        $k['bookings']++;
        $k['lead'] += max(0, (int)round((strtotime($b['check_in']) - strtotime(substr($b['created_at'], 0, 10))) / 86400));
        $k['los'] += (int)$b['nights'];
        $add = function (string $group, string $key, float $v) use (&$by) {
            $by[$group][$key] ??= ['count' => 0, 'value' => 0.0];
            $by[$group][$key]['count']++;
            $by[$group][$key]['value'] += $v;
        };
        $add('source', booking_source_label($b), $total);
        $add('country', $b['guest_country'] ?: 'Not given', $total);
        $ps = $b['payment_status'] === 'paid' ? 'Paid' : ($b['payment_status'] === 'deposit_paid' ? 'Deposit paid' : 'Balance due at property');
        $add('payment_status', $ps, $total);
        $by['payment_status'][$ps]['due'] = ($by['payment_status'][$ps]['due'] ?? 0) + max(0, to_cents($b['total']) - to_cents($b['amount_paid'])) * ($isNoShowPaid ? 0 : $f);
        $seenTypes = [];
        foreach ($in as [$t, , $c, $s]) {
            $by['room_type'][$t] ??= ['count' => 0, 'value' => 0.0, 'sold' => 0];
            $by['room_type'][$t]['value'] += $c;
            $by['room_type'][$t]['sold'] += $s;
            if (!isset($seenTypes[$t])) { $by['room_type'][$t]['count']++; $seenTypes[$t] = 1; }
        }
        // Per month: revenue and taxes (stay date = each night's month; booking date = booking's month).
        $share = [];
        if ($mode === 'booking') $share[substr($b['created_at'], 0, 7)] = 1.0;
        else foreach ($in as [, $d, $c]) $share[substr($d, 0, 7)] = ($share[substr($d, 0, 7)] ?? 0) + ($inC > 0 ? $c / $inC : 1 / count($in));
        foreach ($share as $m => $s) {
            $months[$m] ??= ['room_revenue' => 0.0, 'subtotal' => 0.0, 'service_charge' => 0.0, 'vat' => 0.0, 'total' => 0.0, 'bookings' => 0];
            $months[$m]['room_revenue'] += $inC * $s;
            $months[$m]['service_charge'] += $sc * $s;
            $months[$m]['vat'] += $vat * $s;
            $months[$m]['total'] += $total * $s;
            $months[$m]['subtotal'] += ($total - $sc - $vat) * $s;
        }
        $first = array_key_first($share);
        $months[$first]['bookings']++;
    }
    ksort($months);
    foreach ($by as &$g) uasort($g, fn($a, $b) => $b['value'] <=> $a['value']);
    unset($g);

    $cancellations = (int)val("SELECT COUNT(*) FROM bookings WHERE property_id = ? AND status = 'cancelled' AND cancelled_at >= ? AND cancelled_at < ?", [$pid, $from . ' 00:00:00', $toEx . ' 00:00:00']);
    // Occupancy is always about nights in the period; in stay mode room nights sold come from the same rows.
    $occSold = array_sum(array_column($daily, 'sold'));
    $payments = rows("SELECT provider, COALESCE(method, '') AS method, currency, status, COUNT(*) AS n, SUM(CASE WHEN status = 'refunded' THEN -amount ELSE amount END) AS amount FROM payments
        WHERE property_id = ? AND status IN ('success', 'refunded') AND created_at >= ? AND created_at < ? GROUP BY provider, method, currency, status ORDER BY provider, method, status", [$pid, $from . ' 00:00:00', $toEx . ' 00:00:00']);

    return [
        'from' => $from, 'to' => $to, 'mode' => $mode, 'currency' => $p['currency'], 'types' => $types,
        'kpi' => [
            'occupancy' => $available > 0 ? $occSold / $available * 100 : 0.0,
            'adr' => $k['sold'] > 0 ? $k['room_revenue'] / $k['sold'] : 0.0,
            'revpar' => $available > 0 ? ($mode === 'stay' ? $k['room_revenue'] : array_sum(array_column($daily, 'rev'))) / $available : 0.0,
            'room_revenue' => $k['room_revenue'], 'service_charge' => $k['service_charge'], 'vat' => $k['vat'], 'total' => $k['total'],
            'room_nights_sold' => $k['sold'], 'room_nights_available' => $available, 'occupied_nights' => $occSold, 'ota_nights' => array_sum(array_column($daily, 'ota')),
            'bookings' => $k['bookings'], 'cancellations' => $cancellations,
            'lead_time' => $k['bookings'] ? $k['lead'] / $k['bookings'] : 0.0, 'length_of_stay' => $k['bookings'] ? $k['los'] / $k['bookings'] : 0.0,
        ],
        'by' => $by, 'months' => $months, 'daily' => $daily, 'payments' => $payments,
    ];
}

function cents_out(float $c): string { return from_cents((int)round($c)); }

// KPI definitions for display: key => [label, kind (money|pct|num|days)].
const REPORT_KPIS = [
    'occupancy' => ['Occupancy', 'pct'], 'adr' => ['ADR', 'money'], 'revpar' => ['RevPAR', 'money'], 'room_revenue' => ['Room revenue', 'money'],
    'total' => ['Total revenue (incl. taxes)', 'money'], 'service_charge' => ['Service charge', 'money'], 'vat' => ['VAT', 'money'],
    'bookings' => ['Bookings', 'num'], 'room_nights_sold' => ['Room nights sold', 'num'], 'cancellations' => ['Cancellations', 'num'],
    'lead_time' => ['Avg lead time', 'days'], 'length_of_stay' => ['Avg length of stay', 'nights'],
];

function kpi_text($v, string $kind, string $cur): string
{
    return match ($kind) {
        'money' => money(cents_out((float)$v), $cur),
        'pct' => number_format((float)$v, 1) . '%',
        'days' => number_format((float)$v, 1) . ' days',
        'nights' => number_format((float)$v, 1) . ' nights',
        default => number_format((float)$v),
    };
}

/** Rows of one report section for CSV/PDF/tables: [headers, rows]. */
function report_section(array $r, string $section): array
{
    $cur = $r['currency'];
    $m = fn(float $c) => cents_out($c);
    switch ($section) {
        case 'source':
            return [['Source', 'Bookings', "Value ($cur)"], array_map(fn($k, $v) => [(string)$k, $v['count'], $m($v['value'])], array_keys($r['by']['source']), $r['by']['source'])];
        case 'room_type':
            return [['Room type', 'Bookings', 'Room nights', "Room revenue ($cur)"], array_map(fn($k, $v) => [$r['types'][$k]['name'] ?? '#' . $k, $v['count'], $v['sold'], $m($v['value'])], array_keys($r['by']['room_type']), $r['by']['room_type'])];
        case 'country':
            return [['Guest country', 'Bookings', "Value ($cur)"], array_map(fn($k, $v) => [$k, $v['count'], $m($v['value'])], array_keys($r['by']['country']), $r['by']['country'])];
        case 'payment_status':
            return [['Payment status', 'Bookings', "Value ($cur)", "Still due ($cur)"], array_map(fn($k, $v) => [$k, $v['count'], $m($v['value']), $m($v['due'] ?? 0)], array_keys($r['by']['payment_status']), $r['by']['payment_status'])];
        case 'payments':
            return [['Received', 'How', 'Payments', 'Amount', 'Currency'], array_map(fn($x) => [($x['status'] === 'refunded' ? 'Refunds: ' : '') . ($x['provider'] === 'manual' ? 'At property / by hand' : 'Online'),
                $x['provider'] === 'manual' ? (MANUAL_PAYMENT_METHODS[$x['method']] ?? 'Other') : (PAYMENT_GATEWAYS[$x['provider']]['name'] ?? $x['provider']) . ($x['method'] ? ' · ' . $x['method'] : ''), (int)$x['n'], $x['amount'], $x['currency']], $r['payments'])];
        case 'tax':
            return [['Month', 'Bookings', "Subtotal ($cur)", "Service charge ($cur)", "VAT ($cur)", "Total ($cur)"], array_map(fn($k, $v) => [date('M Y', strtotime($k . '-01')), $v['bookings'], $m($v['subtotal']), $m($v['service_charge']), $m($v['vat']), $m($v['total'])], array_keys($r['months']), $r['months'])];
        case 'daily':
            return [['Date', 'Available room nights', 'Occupied', 'Occupancy %', "Room revenue ($cur)"], array_map(fn($d, $v) => [$d, $v['avail'], $v['sold'], $v['avail'] ? number_format($v['sold'] / $v['avail'] * 100, 1) : '0.0', $m($v['rev'])], array_keys($r['daily']), $r['daily'])];
        default: // overview
            $rows = [];
            foreach (REPORT_KPIS as $key => [$label, $kind]) $rows[] = [$label, $kind === 'money' ? $m($r['kpi'][$key]) : ($kind === 'num' ? (string)$r['kpi'][$key] : number_format((float)$r['kpi'][$key], 1))];
            return [['Measure', 'Value'], $rows];
    }
}

const REPORT_SECTIONS = ['overview' => 'Overview', 'source' => 'By source', 'room_type' => 'By room type', 'country' => 'By guest country',
    'payment_status' => 'By payment status', 'payments' => 'Payments received', 'tax' => 'Tax report', 'daily' => 'Daily occupancy'];

function csv_string(array $headers, array $rows): string
{
    $out = fopen('php://temp', 'w+');
    fputcsv($out, $headers);
    foreach ($rows as $r) fputcsv($out, array_map(fn($c) => is_string($c) && preg_match('/^[=+\-@\t\r]/', $c) ? "'" . $c : $c, $r));
    rewind($out);
    return (string)stream_get_contents($out);
}

/** Simple table PDF (reports, statements). $blocks = list of [title, headers, rows]. Coordinates from the top. */
function table_pdf(string $title, string $subtitle, array $blocks, string $color = '#0E4A2F'): string
{
    $pdf = new TinyPdf();
    $pdf->addPage();
    $pdf->rect(0, 0, TinyPdf::W, 74, $color);
    $pdf->text(40, 36, $title, 18, true, '#FFFFFF');
    $pdf->text(40, 56, $subtitle, 10, false, '#FFFFFF');
    $y = 110;
    foreach ($blocks as [$bt, $headers, $rows]) {
        if ($y > 760) { $pdf->addPage(); $y = 50; }
        $pdf->text(40, $y, $bt, 12, true);
        $y += 20;
        $w = 515 / max(1, count($headers));
        $line = function (array $cells, bool $bold) use (&$y, $pdf, $w) {
            foreach (array_values($cells) as $i => $c) $pdf->text(40 + $i * $w, $y, mb_strimwidth((string)$c, 0, max(6, (int)($w / 5.2)), '...'), 8.5, $bold);
            $y += 14;
        };
        $line($headers, true);
        $pdf->line(40, $y - 10, 555, $y - 10);
        foreach ($rows as $r) {
            if ($y > 800) { $pdf->addPage(); $y = 50; $line($headers, true); }
            $line($r, false);
        }
        if (!$rows) $line(['Nothing in this period.'], false);
        $y += 16;
    }
    return $pdf->output();
}
