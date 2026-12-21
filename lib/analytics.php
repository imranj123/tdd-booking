<?php
declare(strict_types=1);

// Phase 6: insights for one property (feature `advanced_analytics`) and combined reports across properties (feature `portfolio_reports`).
// Rule for combined reports: only properties where the user's own role has reports.view, and money is never added across currencies.

const FUNNEL_STEPS = ['searches' => 'Searches', 'results' => 'Searches with rooms free', 'details' => 'Reached guest details', 'holds' => 'Started a booking', 'bookings' => 'Confirmed'];

/** Counts one step of the website booking funnel for today. Bots, previews, demos and staff test bookings are not counted. */
function funnel_count(array $p, string $step): void
{
    if (!isset(FUNNEL_STEPS[$step]) || $p['status'] !== 'active' || !empty($p['is_demo']) || !feature_on('advanced_analytics', (int)$p['id'])) return;
    if (preg_match('/bot|crawl|spider|slurp|preview|monitor|curl|wget|headless/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''))) return;
    q("INSERT INTO funnel_daily (property_id, day, $step) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE $step = $step + 1", [$p['id'], property_today($p)]);
}

function funnel_report(int $pid, string $from, string $to): array
{
    $r = row('SELECT ' . implode(', ', array_map(fn($s) => "COALESCE(SUM($s), 0) AS $s", array_keys(FUNNEL_STEPS))) . ' FROM funnel_daily WHERE property_id = ? AND day >= ? AND day <= ?', [$pid, $from, $to]);
    return array_map('intval', $r ?: array_fill_keys(array_keys(FUNNEL_STEPS), 0));
}

/** The newest pace snapshot taken on or before $day (within 3 days), or null. */
function pace_snapshot_day(int $pid, string $day): ?string
{
    $d = val('SELECT MAX(taken_on) FROM booking_pace_daily WHERE property_id = ? AND taken_on <= ? AND taken_on >= ?', [$pid, $day, add_days($day, -3)]);
    return $d ?: null;
}

/** [stay month => [nights, revenue cents]] on the books in one snapshot, for stay dates in [from, toEx). */
function pace_by_month(int $pid, ?string $takenOn, string $from, string $toEx, int $shiftYears = 0): array
{
    if (!$takenOn) return [];
    $out = [];
    foreach (rows('SELECT DATE_FORMAT(stay_date, "%Y-%m") AS m, SUM(nights_sold + ota_nights) AS n, SUM(room_revenue) AS r FROM booking_pace_daily
        WHERE property_id = ? AND taken_on = ? AND stay_date >= ? AND stay_date < ? GROUP BY m', [$pid, $takenOn, $from, $toEx]) as $r) {
        $m = $shiftYears ? date('Y-m', strtotime($r['m'] . '-01 +' . $shiftYears . ' year')) : $r['m'];
        $out[$m] = [(int)$r['n'], to_cents($r['r'])];
    }
    return $out;
}

/**
 * Booking pace for the next 6 stay months: on the books now, picked up in the last 7 and 30 days, and the same point last year.
 * Pace history only exists from the day saving started; missing comparisons are shown as unknown, never as zero.
 */
function pace_report(array $p): array
{
    $pid = (int)$p['id'];
    $today = property_today($p);
    $from = substr($today, 0, 7) . '-01';
    $toEx = date('Y-m-01', strtotime($from . ' +6 months'));
    $now = pace_snapshot_day($pid, $today);
    $w = pace_snapshot_day($pid, add_days($today, -7));
    $m = pace_snapshot_day($pid, add_days($today, -30));
    $ly = pace_snapshot_day($pid, date('Y-m-d', strtotime($today . ' -1 year')));
    $nowB = pace_by_month($pid, $now, $from, $toEx);
    $wB = pace_by_month($pid, $w, $from, $toEx);
    $mB = pace_by_month($pid, $m, $from, $toEx);
    $lyB = pace_by_month($pid, $ly, date('Y-m-d', strtotime($from . ' -1 year')), date('Y-m-d', strtotime($toEx . ' -1 year')), 1);
    $rows = [];
    for ($d = $from; $d < $toEx; $d = date('Y-m-01', strtotime($d . ' +1 month'))) {
        $k = substr($d, 0, 7);
        $n = $nowB[$k] ?? [0, 0];
        $rows[$k] = ['nights' => $n[0], 'revenue' => $n[1],
            'pickup_7' => $w ? $n[0] - ($wB[$k][0] ?? 0) : null, 'pickup_30' => $m ? $n[0] - ($mB[$k][0] ?? 0) : null,
            'last_year' => $ly ? ($lyB[$k][0] ?? 0) : null];
    }
    return ['snapshot' => $now, 'has_week' => (bool)$w, 'has_month' => (bool)$m, 'has_last_year' => (bool)$ly, 'months' => $rows];
}

/**
 * Forecast for the next 3 stay months: on the books now + what was picked up last year from the same point to the end of that month.
 * Shown only when last year's month had at least FORECAST_MIN_NIGHTS sold nights; small numbers give misleading forecasts.
 */
const FORECAST_MIN_NIGHTS = 30;

function forecast_report(array $p): array
{
    $pid = (int)$p['id'];
    $today = property_today($p);
    $ly = pace_snapshot_day($pid, date('Y-m-d', strtotime($today . ' -1 year')));
    $out = [];
    $start = substr($today, 0, 7) . '-01';
    for ($i = 0; $i < 3; $i++) {
        $mFrom = date('Y-m-01', strtotime($start . " +$i month"));
        $mTo = date('Y-m-01', strtotime($mFrom . ' +1 month'));
        $k = substr($mFrom, 0, 7);
        $books = (int)val('SELECT COALESCE(SUM(nights_sold + ota_nights), 0) FROM stats_daily WHERE property_id = ? AND date >= ? AND date < ?', [$pid, $mFrom, $mTo]);
        $avail = (int)val('SELECT COALESCE(SUM(units_available), 0) FROM stats_daily WHERE property_id = ? AND date >= ? AND date < ?', [$pid, $mFrom, $mTo]);
        $lyFrom = date('Y-m-d', strtotime($mFrom . ' -1 year'));
        $lyTo = date('Y-m-d', strtotime($mTo . ' -1 year'));
        $lyFinal = (int)val('SELECT COALESCE(SUM(nights_sold + ota_nights), 0) FROM stats_daily WHERE property_id = ? AND date >= ? AND date < ?', [$pid, $lyFrom, $lyTo]);
        $lyThen = $ly ? (int)val('SELECT COALESCE(SUM(nights_sold + ota_nights), 0) FROM booking_pace_daily WHERE property_id = ? AND taken_on = ? AND stay_date >= ? AND stay_date < ?', [$pid, $ly, $lyFrom, $lyTo]) : null;
        $ok = $lyThen !== null && $lyFinal >= FORECAST_MIN_NIGHTS;
        $expected = $ok ? min($avail ?: PHP_INT_MAX, $books + max(0, $lyFinal - $lyThen)) : null;
        $out[$k] = ['on_books' => $books, 'available' => $avail, 'expected' => $expected, 'occupancy' => $expected !== null && $avail ? $expected / $avail * 100 : null];
    }
    return $out;
}

/** Last 12 months of stays: direct (website + staff) against OTA. OTA income is only known for reservations turned into bookings. */
function channel_trend(array $p): array
{
    $pid = (int)$p['id'];
    $end = date('Y-m-01', strtotime(property_today($p) . ' +1 month'));
    $start = date('Y-m-01', strtotime($end . ' -12 months'));
    $out = [];
    for ($d = $start; $d < $end; $d = date('Y-m-01', strtotime($d . ' +1 month'))) $out[substr($d, 0, 7)] = ['direct_nights' => 0, 'direct_revenue' => 0, 'ota_nights' => 0, 'ota_revenue' => 0, 'ota_blocked' => 0];
    foreach (rows("SELECT DATE_FORMAT(check_in, '%Y-%m') AS m, source = 'ota' AS ota, SUM(nights) AS n, SUM(total) AS t FROM bookings
        WHERE property_id = ? AND is_test = 0 AND check_in >= ? AND check_in < ? AND status IN ('confirmed', 'checked_in', 'checked_out', 'no_show') GROUP BY m, ota", [$pid, $start, $end]) as $r) {
        if (!isset($out[$r['m']])) continue;
        $pre = $r['ota'] ? 'ota' : 'direct';
        $out[$r['m']][$pre . '_nights'] += (int)$r['n'];
        $out[$r['m']][$pre . '_revenue'] += to_cents($r['t']);
    }
    // Plain Airbnb / Booking.com blocks: nights are known, income is not.
    foreach (rows("SELECT DATE_FORMAT(date, '%Y-%m') AS m, SUM(ota_nights) AS n FROM stats_daily WHERE property_id = ? AND date >= ? AND date < ? GROUP BY m", [$pid, $start, $end]) as $r) {
        if (isset($out[$r['m']])) $out[$r['m']]['ota_blocked'] = (int)$r['n'];
    }
    return $out;
}

/* ---------- Combined reports ---------- */

/** Properties this user may see in combined reports: their own memberships whose role has reports.view, with the feature on. */
function portfolio_properties(array $u, ?int $orgId = null): array
{
    $list = [];
    foreach (memberships((int)$u['id']) as $m) {
        if (!in_array('reports.view', ROLE_PERMS[$m['role']] ?? [], true) || !feature_on('portfolio_reports', (int)$m['id'])) continue;
        $p = row('SELECT * FROM properties WHERE id = ?', [$m['id']]);
        if ($orgId !== null && (int)$p['organisation_id'] !== $orgId) continue;
        $list[] = $p;
    }
    return $list;
}

/** One row per property, then totals per currency (never across currencies). */
function portfolio_report(array $props, string $from, string $to): array
{
    $rows = [];
    $tot = [];
    foreach ($props as $p) {
        $r = report_data($p, $from, $to);
        $k = $r['kpi'];
        $rows[] = ['property' => $p, 'currency' => $p['currency'], 'kpi' => $k];
        $c = $p['currency'];
        $tot[$c] ??= ['properties' => 0, 'room_revenue' => 0.0, 'total' => 0.0, 'sold' => 0, 'available' => 0, 'occupied' => 0, 'bookings' => 0];
        $tot[$c]['properties']++;
        $tot[$c]['room_revenue'] += $k['room_revenue'];
        $tot[$c]['total'] += $k['total'];
        $tot[$c]['sold'] += $k['room_nights_sold'];
        $tot[$c]['available'] += $k['room_nights_available'];
        $tot[$c]['occupied'] += $k['occupied_nights'];
        $tot[$c]['bookings'] += $k['bookings'];
    }
    ksort($tot);
    return ['rows' => $rows, 'totals' => $tot];
}
