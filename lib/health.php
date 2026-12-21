<?php
declare(strict_types=1);

// Scheduled jobs and system health. every / late are minutes: a job with no good run for `late` minutes counts as stopped.
const JOBS = [
    'frequent' => ['name' => 'Holds, payments and emails', 'every' => 5, 'late' => 20, 'cron' => '*/5 * * * *', 'file' => 'bin/expire_holds.php'],
    'ical' => ['name' => 'Calendar sync', 'every' => 15, 'late' => 60, 'cron' => '*/15 * * * *', 'file' => 'bin/ical_sync.php'],
    'daily' => ['name' => 'Nightly reports and statements', 'every' => 1440, 'late' => 1560, 'cron' => '30 2 * * *', 'file' => 'bin/daily.php'],
];
const JOB_HISTORY_DAYS = 14;

/**
 * Runs a job and records it. $f gets a $step(name, callable, fallback) helper: one failing step never stops the others.
 * Only the step name and the kind of error are stored, because error texts can hold guest details. The text is in the server error log.
 */
function track_job(string $job, callable $f): string
{
    $id = null;
    try { $id = insert('job_runs', ['job' => $job, 'status' => 'running', 'started_at' => now()]); } catch (Throwable $e) { error_log('[tdd-booking] job history: ' . $e->getMessage()); }
    $failed = [];
    $step = function (string $name, callable $do, $else = 0) use (&$failed, $job) {
        try { return $do(); } catch (Throwable $e) {
            error_log("[tdd-booking] job $job, $name: " . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $failed[] = $name . ' (' . get_class($e) . ')';
            return $else;
        }
    };
    $out = (string)$step('job', fn() => $f($step), '');
    if ($failed) $out = trim("$out; failed: " . implode(', ', $failed), '; ');
    if ($id) $step('job history', fn() => update_where('job_runs', ['status' => $failed ? 'failed' : 'ok', 'summary' => mb_substr($out, 0, 500), 'finished_at' => now()], 'id = ?', [$id]));
    $step('health alerts', fn() => send_health_alerts());
    return $out;
}

// Cron (every 5 minutes), safe to repeat.
function run_frequent_jobs(): string
{
    return track_job('frequent', function (callable $step): string {
        $pay = $step('payments', fn() => recover_unapplied_payments());
        $r = $step('holds', fn() => expire_holds(), ['rows' => 0, 'bookings' => 0]);
        $a = $step('requests', fn() => expire_approvals(), ['expired' => 0, 'reminded' => 0]);
        $sent = $step('emails', fn() => retry_email_queue());
        $step('exchange rates', fn() => refresh_exchange_rates_if_stale());
        $step('guest emails', fn() => send_guest_messages());
        $step('checkout recovery', fn() => send_checkout_recoveries());
        return "Expired holds: {$r['rows']} nights, {$r['bookings']} bookings; requests expired: {$a['expired']}, reminded: {$a['reminded']}; payments recovered: $pay; emails sent: $sent";
    });
}

// Cron (every 15 minutes).
function run_ical_job(): string
{
    return track_job('ical', function (): string {
        [$n, $failed] = ical_sync_due();
        return "iCal: $n calendars checked, $failed failed";
    });
}

// Cron (nightly): report stats, rates, last month's draft statements, clean-up. Safe to run again the same day.
function run_daily_jobs(): string
{
    return track_job('daily', function (callable $step): string {
        $step('demo reset', fn() => reset_demo_properties());
        $s = $step('reports', fn() => stats_rebuild_all());
        $step('housekeeping tasks', fn() => plan_housekeeping_day());
        $step('booking pace', fn() => save_booking_pace_all());
        $fx = $step('exchange rates', fn() => refresh_exchange_rates());
        $n = $step('statements', fn() => generate_all_statements());
        $chk = $step('payment checks', fn() => reconcile_all());
        $rem = $step('statement reminders', fn() => send_statement_reminders());
        $step('hold addresses', fn() => q('UPDATE bookings SET hold_ip = NULL WHERE hold_ip IS NOT NULL AND created_at < ?', [date('Y-m-d H:i:s', time() - 7 * 86400)]));
        $step('activity log', fn() => clean_activity_log());
        $step('online check-in clean-up', fn() => purge_old_registrations());
        $step('channel outbox clean-up', fn() => prune_channel_outbox());
        $step('job history clean-up', fn() => q('DELETE FROM job_runs WHERE started_at < ?', [date('Y-m-d H:i:s', time() - JOB_HISTORY_DAYS * 86400)]));
        return "stats rebuilt for $s properties; statements drafted/refreshed: $n; payments to check: $chk; reminders: $rem; exchange rates updated: $fx";
    });
}

/* ---------------- Job status ---------------- */

// When job history began, so a new install isn't reported as stopped before its jobs had a chance to run.
function jobs_tracked_since(): int
{
    $t = array_filter([val("SELECT ran_at FROM migrations WHERE name = '027_phase1_operations'"), val('SELECT MIN(started_at) FROM job_runs')]);
    return $t ? min(array_map('strtotime', $t)) : time();
}

/** state: ok | waiting (never seen yet, still early) | failing (last run had an error) | stopped. */
function job_status(string $job): array
{
    $j = JOBS[$job];
    $since = jobs_tracked_since();
    $ok = val("SELECT MAX(finished_at) FROM job_runs WHERE job = ? AND status = 'ok'", [$job]);
    $last = row("SELECT * FROM job_runs WHERE job = ? AND status <> 'running' ORDER BY id DESC LIMIT 1", [$job]);
    $late = time() - ($ok ? strtotime($ok) : $since) > $j['late'] * 60;
    $state = $late ? 'stopped' : ($last && $last['status'] === 'failed' ? 'failing' : ($ok ? 'ok' : 'waiting'));
    return ['state' => $state, 'last_ok' => $ok, 'last' => $last] + job_week($job, $since);
}

/** Last 7 days: good and failed runs, longest gap in minutes, and whether it ran regularly for 7 full days. */
function job_week(string $job, int $since): array
{
    $from = time() - 7 * 86400;
    $start = max($from, $since);
    $ok = $failed = $gap = 0;
    $prev = $start;
    foreach (rows("SELECT status, finished_at FROM job_runs WHERE job = ? AND status <> 'running' AND finished_at >= ? ORDER BY finished_at, id", [$job, date('Y-m-d H:i:s', $start)]) as $r) {
        if ($r['status'] === 'failed') { $failed++; continue; }
        $ok++;
        $gap = max($gap, strtotime($r['finished_at']) - $prev);
        $prev = strtotime($r['finished_at']);
    }
    $gap = intdiv(max($gap, time() - $prev), 60);
    return ['runs_ok' => $ok, 'runs_failed' => $failed, 'gap' => $gap, 'proven' => $since <= $from && $gap <= JOBS[$job]['late']];
}

/* ---------------- Checks ---------------- */

// Each check: key => [label, state (ok | info | warn | bad), text, link or null]. "bad" sends an alert.
// These critical ones also turn the public health address to 503.
function health_critical(): array
{
    $out = [];
    foreach (JOBS as $k => $j) {
        $s = job_status($k);
        $ago = $s['last_ok'] ? 'Last good run: ' . nice_datetime($s['last_ok']) . '.' : 'No good run seen yet.';
        $out["job_$k"] = [$j['name'], ['ok' => 'ok', 'waiting' => 'info', 'failing' => 'warn', 'stopped' => 'bad'][$s['state']],
            ['ok' => $ago, 'waiting' => 'Waiting for its first run.', 'failing' => 'The last run had an error. ' . $ago, 'stopped' => 'This job has stopped. ' . $ago][$s['state']], null];
    }
    $n = (int)val('SELECT COUNT(*) FROM payments WHERE applied = 0 AND updated_at < ?', [date('Y-m-d H:i:s', time() - 900)]);
    $out['payments_stuck'] = ['Paid but not confirmed', $n ? 'bad' : 'ok', $n ? "$n payment(s) arrived but the booking was not confirmed within 15 minutes." : 'None.', '/admin/payment-conflicts'];
    $done = array_column(rows('SELECT name FROM migrations'), 'name');
    $todo = array_diff(array_map(fn($f) => basename($f, '.sql'), glob(APP_ROOT . '/migrations/*.sql') ?: []), $done);
    $out['migrations'] = ['Database updates', $todo ? 'bad' : 'ok', $todo ? count($todo) . ' update(s) have not run.' : 'All done.', null];
    return $out;
}

function health_checks(): array
{
    $ago = fn(int $min): string => date('Y-m-d H:i:s', time() - $min * 60);
    $out = health_critical();
    $count = function (string $key, string $label, int $n, string $text, ?string $link = null) use (&$out) {
        $out[$key] = [$label, $n ? 'warn' : 'ok', $n ? "$n $text" : 'None.', $link];
    };

    $log = env('MAIL_DRIVER', 'log') === 'log';
    $out['mail'] = ['Email sending', $log ? 'bad' : 'ok', $log ? 'This server only writes emails to a file. Nothing is sent.' : 'Switched on.', null];
    $count('mail_failed', 'Failed emails, last 24 hours', (int)val("SELECT COUNT(*) FROM email_log WHERE status = 'failed' AND created_at >= ?", [$ago(1440)]), 'could not be sent after several tries.');
    $count('mail_waiting', 'Emails waiting over 30 minutes', (int)val("SELECT COUNT(*) FROM email_log WHERE status = 'queued' AND created_at < ?", [$ago(30)]), 'still waiting to be sent.');
    $count('calendars', 'Calendars that can\'t be read', (int)val('SELECT COUNT(*) FROM calendar_connections WHERE is_active = 1 AND import_url IS NOT NULL AND fail_count >= 3'), 'failed 3 times or more in a row. The last good dates are kept.');
    $count('ical_conflicts', 'Open double bookings', (int)val("SELECT COUNT(*) FROM ical_conflicts WHERE status = 'open'"), 'waiting for the property to sort out.');
    $count('payment_conflicts', 'Open payment conflicts', (int)val("SELECT COUNT(*) FROM bookings WHERE status = 'payment_conflict'"), 'to sort out.', '/admin/payment-conflicts');
    $count('payment_checks', 'Payments to check', (int)val("SELECT COUNT(*) FROM reconciliation_items WHERE status = 'open'"), 'need a look.', '/admin/payment-checks');
    $count('statements', 'Failed statements, last 2 days', (int)val("SELECT COUNT(DISTINCT property_id) FROM activity_logs WHERE action = 'statement.failed' AND created_at >= ?", [$ago(2880)]), 'property statement(s) could not be made.', '/admin/activity?action=statement.failed');

    $count('two_step', 'Super admins without two-step sign-in', (int)val('SELECT COUNT(*) FROM users WHERE is_super_admin = 1 AND totp_enabled_at IS NULL'), 'can sign in with only a password. Each person sets it up under My account.', '/account/two-step');
    $fx = val('SELECT MAX(fetched_at) FROM exchange_rates');
    $old = !$fx || strtotime($fx) < time() - 3 * 86400;
    $out['rates'] = ['Exchange rates', $old ? 'warn' : 'ok', $fx ? 'Last updated ' . nice_datetime($fx) . '.' : 'Never fetched. Converted prices are hidden.', null];

    $bad = activity_changed_ids(rows('SELECT * FROM activity_logs ORDER BY id DESC LIMIT 1000'));
    $out['activity'] = ['Activity log', $bad ? 'bad' : 'ok', $bad ? count($bad) . ' of the last 1,000 entries were changed outside the app.' : 'No changed entries in the last 1,000.', '/admin/activity'];

    $dir = storage_path();
    $free = function_exists('disk_free_space') ? @disk_free_space($dir) : false;
    $low = $free !== false && $free < 500 * 1048576;
    $out['storage'] = ['File storage', !is_writable($dir) ? 'bad' : ($low ? 'warn' : 'ok'), !is_writable($dir) ? 'The storage folder can\'t be written to.' : ($low ? 'Less than 500 MB free on the server.' : 'Working.'), null];
    if (is_production() && app_debug()) $out['debug'] = ['Debug mode', 'bad', 'Error details are shown to visitors. Set APP_DEBUG=false.', null];
    return $out;
}

/**
 * Emails super admins about new "bad" checks, then once a day while they last. Any job that still runs reports the ones that
 * stopped; if all of them stop, only an outside monitor on /_system/health can tell. Returns the number of problems emailed.
 */
function send_health_alerts(): int
{
    if ((int)val("SELECT GET_LOCK(LEFT(CONCAT('tdd_health_', DATABASE()), 64), 0)") !== 1) return 0;
    try {
        $bad = array_filter(health_checks(), fn($c) => $c[1] === 'bad');
        $known = array_column(rows('SELECT * FROM health_alerts'), 'alerted_at', 'name');
        foreach (array_diff(array_keys($known), array_keys($bad)) as $k) q('DELETE FROM health_alerts WHERE name = ?', [$k]);
        $due = array_filter($bad, fn($k) => !isset($known[$k]) || strtotime($known[$k]) <= time() - 86400, ARRAY_FILTER_USE_KEY);
        if (!$due) return 0;
        foreach (array_keys($due) as $k) q('INSERT INTO health_alerts (name, since, alerted_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE alerted_at = VALUES(alerted_at)', [$k, now(), now()]);
        $list = implode('', array_map(fn($c) => '<li><b>' . h($c[0]) . ':</b> ' . h($c[2]) . '</li>', $due));
        $html = mail_layout('The booking system needs attention', '<p>On ' . h((string)parse_url(app_url(), PHP_URL_HOST)) . ':</p><ul>' . $list . '</ul><p>You get this once a day until it is fixed.</p>', 'Open system health', app_url('/admin/health'));
        foreach (array_column(rows('SELECT email FROM users WHERE is_super_admin = 1'), 'email') as $to) {
            queue_email(['id' => null, 'name' => BRAND], null, $to, 'health_alert', 'System alert: ' . implode(', ', array_column($due, 0)), $html);
        }
        return count($due);
    } finally {
        q("SELECT RELEASE_LOCK(LEFT(CONCAT('tdd_health_', DATABASE()), 64))");
    }
}
