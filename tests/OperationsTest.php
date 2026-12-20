<?php
declare(strict_types=1);

// Phase 1: feature flags, activity log (changes, seal, clean-up, owner view), job history, health checks and alerts.

function op_admin(): array { return make_user(['is_super_admin' => 1, 'email' => 'boss@tdd.test', 'name' => 'Boss Person']); }
function op_ago(int $minutes): string { return date('Y-m-d H:i:s', time() - $minutes * 60); }
function op_run(string $job, int $minutesAgo, string $status = 'ok'): void
{
    insert('job_runs', ['job' => $job, 'status' => $status, 'summary' => 'x', 'started_at' => op_ago($minutesAgo), 'finished_at' => $status === 'running' ? null : op_ago($minutesAgo)]);
}
function op_all_jobs_ok(): void { foreach (array_keys(JOBS) as $j) op_run($j, 1); }
function op_changes(string $action): array { return json_decode((string)val('SELECT meta FROM activity_logs WHERE action = ? ORDER BY id DESC LIMIT 1', [$action]), true)['changes'] ?? []; }

/* ---------- Feature flags ---------- */

function test_feature_modes(): void
{
    $a = make_property();
    $b = make_property();
    $f = 'owner_activity_log';
    $on = fn() => [feature_on($f, (int)$a['id']), feature_on($f, (int)$b['id'])];
    assert_eq([false, false], $on(), 'off until switched on');
    save_feature($f, 'selected', [(int)$a['id'], 999999]);
    assert_eq([true, false], $on());
    assert_eq(1, (int)val('SELECT COUNT(*) FROM property_features'), 'unknown properties are ignored');
    save_feature($f, 'on', [(int)$a['id']]);
    assert_eq([true, true], $on());
    save_feature($f, 'off', [(int)$a['id']]);
    assert_eq([false, false], $on(), 'off wins over the chosen list');
    save_feature($f, 'selected', [(int)$b['id']]);
    assert_eq([false, true], $on());
    assert_throws(fn() => feature_on('typo', 1));
    assert_throws(fn() => save_feature($f, 'maybe', []));
}

function test_feature_is_enforced_by_the_server(): void
{
    $p = make_property();
    $o = owner_of($p);
    act_as($o, $p);
    assert_status(404, http('GET', '/dashboard/activity'));
    assert_not_contains('/dashboard/activity', http('GET', '/dashboard')['body']);
    save_feature('owner_activity_log', 'selected', [(int)$p['id']]);
    assert_status(200, http('GET', '/dashboard/activity'));
    assert_contains('/dashboard/activity', http('GET', '/dashboard')['body']);
}

function test_features_page_is_for_super_admins_only(): void
{
    $p = make_property(['name' => 'Flag Villa']);
    act_as(owner_of($p), $p);
    $post = ['feature' => 'owner_activity_log', 'mode' => 'on'];
    assert_status(403, http('GET', '/admin/features'));
    assert_status(403, http('POST', '/admin/features', $post));
    assert_status(403, http('GET', '/admin/health'));
    act_as(op_admin());
    assert_contains('Flag Villa', http('GET', '/admin/features')['body']);
    http('POST', '/admin/features', ['mode' => 'selected', 'property_ids' => [(string)$p['id']]] + $post);
    assert_true(feature_on('owner_activity_log', (int)$p['id']));
    assert_contains('Activity log for owners', http('GET', '/admin/properties/' . $p['id'])['body']);
    assert_eq(1, (int)val("SELECT COUNT(*) FROM activity_logs WHERE action = 'feature.property_added' AND property_id = ?", [$p['id']]));
    assert_status(400, http('POST', '/admin/features', ['feature' => 'nope', 'mode' => 'on']));
    assert_status(400, http('POST', '/admin/features', ['feature' => 'owner_activity_log', 'mode' => 'nope']));
}

/* ---------- Activity log ---------- */

function test_change_set_ignores_formatting(): void
{
    assert_eq([], change_set(['t' => '14:00:00', 'j' => '["a", "b"]', 'n' => null, 'x' => 5], ['t' => '14:00', 'j' => '["a","b"]', 'n' => '', 'x' => '5', 'updated_at' => 'now']));
    assert_eq(['a' => ['from' => '1', 'to' => '2'], 'b' => ['from' => null, 'to' => 'x']], change_set(['a' => 1], ['a' => 2, 'b' => 'x']));
    assert_eq(120, mb_strlen(change_set([], ['a' => str_repeat('é', 500)])['a']['to']));
}

function test_settings_log_old_and_new_values(): void
{
    $p = make_property(['city' => 'Ella']);
    act_as(op_admin());
    $form = array_map(fn($v) => (string)$v, array_intersect_key($p, array_flip(array_merge(...array_values(PROPERTY_GROUPS)))));
    $res = http('POST', '/admin/properties/' . $p['id'] . '/edit', ['city' => 'Kandy'] + $form);
    assert_status(302, $res);
    $c = op_changes('property.updated');
    assert_eq([['city'], 'Ella', 'Kandy'], [array_keys($c), $c['city']['from'], $c['city']['to']], 'only what really changed');

    $plan = insert('plans', ['name' => 'Pro', 'billing_type' => 'commission', 'commission_percent' => '5.00', 'commission_base' => 'excl_tax', 'commission_sources' => 'website', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    http('POST', "/admin/plans/$plan/edit", ['name' => 'Pro', 'billing_type' => 'commission', 'commission_percent' => '6', 'commission_base' => 'excl_tax', 'commission_sources' => 'website', 'is_active' => '1']);
    $c = op_changes('plan.updated');
    assert_eq(['5.00', '6.00'], [$c['commission_percent']['from'], $c['commission_percent']['to']]);
}

function test_payment_setting_values_are_never_logged(): void
{
    $p = make_property();
    act_as(owner_of($p), $p);
    http('POST', '/dashboard/settings/payments', ['gateway' => 'payhere', 'mode' => 'sandbox', 'is_enabled' => '1', 'config' => ['merchant_id' => '1219999'], 'secret' => ['merchant_secret' => 'TopSecretValue123']]);
    $meta = (string)val("SELECT meta FROM activity_logs WHERE action = 'payments.updated'");
    assert_contains('merchant_id', $meta);
    assert_not_contains('1219999', $meta);
    assert_not_contains('TopSecretValue123', $meta);
}

function test_seal_finds_changed_entries(): void
{
    $p = make_property();
    insert('activity_logs', ['action' => 'old.entry', 'created_at' => now()]);                  // from before seals existed
    set_platform_setting('activity_unsealed_up_to', (string)val('SELECT MAX(id) FROM activity_logs'));
    log_activity('rates.base_changed', ['property_id' => (int)$p['id'], 'entity_type' => 'room_type', 'entity_id' => 4, 'meta' => ['z' => 1, 'name' => 'Ünït "A"/B', 'base_rate' => ['to' => '5.00', 'from' => null], 'on' => true, 'list' => [3, 1]]]);
    log_activity('auth.login');
    $all = fn() => rows('SELECT * FROM activity_logs ORDER BY id');
    assert_eq([], activity_changed_ids($all()), 'untouched entries match after a trip through the database');
    $id = (int)$all()[1]['id'];
    q("UPDATE activity_logs SET meta = JSON_SET(meta, '$.base_rate.to', '4.00') WHERE id = ?", [$id]);
    assert_eq([$id], activity_changed_ids($all()));
    q('UPDATE activity_logs SET seal = NULL WHERE id = ?', [$id]);
    assert_eq([$id], activity_changed_ids($all()), 'removing the seal does not hide it');
    act_as(op_admin());
    assert_contains('Changed outside the app', http('GET', '/admin/activity')['body']);
    assert_eq('bad', health_checks()['activity'][1]);
}

function test_clean_up_keeps_important_entries(): void
{
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    foreach (['auth.login_failed', 'payment.refund_recorded', 'settings.updated'] as $a) log_activity($a, ['meta' => ['k' => $a]]);
    $old = date('Y-m-d H:i:s', strtotime('-13 months'));
    foreach (rows('SELECT * FROM activity_logs') as $e) q('UPDATE activity_logs SET created_at = ?, seal = ? WHERE id = ?', [$old, activity_seal(['created_at' => $old] + $e), $e['id']]);
    log_activity('auth.login_failed', ['meta' => ['email' => 'x@y.test']]);
    assert_eq(1, clean_activity_log());
    assert_eq(['payment.refund_recorded', 'settings.updated', 'auth.login_failed'], array_column(rows('SELECT action FROM activity_logs ORDER BY id'), 'action'));
    assert_eq([null, null, '203.0.113.9'], array_column(rows('SELECT ip FROM activity_logs ORDER BY id'), 'ip'));
    assert_eq([], activity_changed_ids(rows('SELECT * FROM activity_logs')), 'clearing the address does not break the seal');
}

function test_owner_activity_page_shows_own_property_only(): void
{
    $a = make_property();
    $b = make_property();
    save_feature('owner_activity_log', 'on', []);
    $oa = owner_of($a);
    $admin = op_admin();
    log_activity('rates.base_changed', ['property_id' => (int)$a['id'], 'user_id' => (int)$oa['id'], 'meta' => ['name' => 'Sea <b>Room</b>', 'base_rate' => ['from' => '100.00', 'to' => '120.00']]]);
    log_activity('settings.updated', ['property_id' => (int)$a['id'], 'user_id' => (int)$admin['id'], 'meta' => ['section' => 'Property details', 'fields' => ['city'], 'changes' => ['city' => ['from' => 'Ella', 'to' => 'Kandy']]]]);
    log_activity('statement.failed', ['property_id' => (int)$a['id'], 'user_id' => null, 'meta' => ['error' => 'INTERNAL-TEXT']]);
    log_activity('rates.base_changed', ['property_id' => (int)$b['id'], 'user_id' => null, 'meta' => ['name' => 'OTHER-HOTEL']]);
    act_as($oa, $a);
    $body = http('GET', '/dashboard/activity?property_id=' . $b['id'])['body'];
    assert_contains('Base rate: 100.00 → 120.00', $body);
    assert_contains('City / town: Ella → Kandy', $body);
    assert_contains('Sea &lt;b&gt;Room', $body, 'escaped');
    assert_contains(BRAND . ' support', $body);
    foreach (['Boss Person', 'boss@tdd.test', 'INTERNAL-TEXT', 'OTHER-HOTEL', '203.0.113'] as $x) assert_not_contains($x, $body);
    assert_not_contains('Base rate:', http('GET', '/dashboard/activity?show=settings')['body']);
    assert_status(200, http('GET', '/dashboard/activity?show=billing&page=3'));
    foreach (['manager' => 200, 'front_desk' => 403] as $role => $status) {
        $u = make_user();
        add_member($a, $u, $role);
        act_as($u, $a);
        assert_status($status, http('GET', '/dashboard/activity'), $role);
    }
}

function test_activity_details_handle_every_shape(): void
{
    $d = fn(array $m) => activity_details(['meta' => e_json($m)]);
    assert_eq(['2026-01-01 → 2026-01-03'], $d(['from' => '2026-01-01', 'to' => '2026-01-03', 'units' => [1]]));
    assert_eq(['5, 6 → empty'], $d(['from' => ['5', '6'], 'to' => []]));
    assert_eq(['Nightly rate: 10.00 → 12.00'], $d(['from' => ['name' => 'Peak', 'nightly_rate' => '10.00'], 'to' => ['name' => 'Peak', 'nightly_rate' => '12.00']]));
    assert_eq([], activity_details(['meta' => null]));
}

/* ---------- Jobs ---------- */

function test_jobs_are_recorded(): void
{
    assert_contains('Expired holds: 0 nights', run_frequent_jobs());
    assert_contains('iCal: 0 calendars checked, 0 failed', run_ical_job());
    run_daily_jobs();
    assert_eq([['job' => 'frequent', 'status' => 'ok'], ['job' => 'ical', 'status' => 'ok'], ['job' => 'daily', 'status' => 'ok']], rows('SELECT job, status FROM job_runs ORDER BY id'));
    foreach (array_keys(JOBS) as $j) assert_eq('ok', job_status($j)['state']);
}

function test_failed_step_is_recorded_without_details_and_others_still_run(): void
{
    $ran = false;
    $log = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
    try {
        $out = track_job('daily', function (callable $step) use (&$ran): string {
            $n = $step('reports', fn() => throw new RuntimeException('guest ana@example.com'), 7);
            $step('next', function () use (&$ran) { $ran = true; });
            return "n=$n";
        });
        assert_true($ran);
        assert_eq('n=7; failed: reports (RuntimeException)', $out);
        assert_eq('failed', val('SELECT status FROM job_runs'));
        assert_not_contains('ana@', (string)val('SELECT summary FROM job_runs'));
        assert_contains('failed: job (TypeError)', track_job('ical', fn() => strlen([])));        // the whole job breaks
        assert_eq(2, (int)val("SELECT COUNT(*) FROM job_runs WHERE status = 'failed'"));
    } finally {
        ini_set('error_log', (string)$log);
    }
}

function test_job_states(): void
{
    $state = fn() => job_status('frequent')['state'];
    assert_eq('waiting', $state(), 'a new install is not called stopped');
    op_run('ical', 25);                                                                        // history began 25 minutes ago
    assert_eq('stopped', $state(), 'never ran and is late');
    op_run('frequent', 19);
    assert_eq('ok', $state());
    op_run('frequent', 2, 'failed');
    assert_eq('failing', $state());
    q("UPDATE job_runs SET finished_at = ? WHERE job = 'frequent' AND status = 'ok'", [op_ago(21)]);
    assert_eq('stopped', $state(), 'failing runs do not count as running');
    op_run('daily', 25 * 60);
    assert_eq('ok', job_status('daily')['state']);
    q("UPDATE job_runs SET finished_at = ? WHERE job = 'daily'", [op_ago(27 * 60)]);
    assert_eq('stopped', job_status('daily')['state']);
}

function test_seven_steady_days_are_proven(): void
{
    for ($d = 0; $d <= 8; $d++) op_run('daily', $d * 1440 + 10);
    $s = job_status('daily');
    assert_eq([true, 7, 1440], [$s['proven'], $s['runs_ok'], $s['gap']]);
    q("DELETE FROM job_runs WHERE started_at BETWEEN ? AND ?", [op_ago(3 * 1440 + 60), op_ago(3 * 1440 - 60)]);
    $s = job_status('daily');
    assert_eq([false, 2880], [$s['proven'], $s['gap']], 'one missed night shows');
    q('DELETE FROM job_runs');
    op_run('daily', 10);
    assert_false(job_status('daily')['proven'], 'one day is not a week');
}

function test_old_job_history_is_removed(): void
{
    op_run('ical', 15 * 1440);
    op_run('ical', 13 * 1440);
    run_daily_jobs();
    assert_eq(1, (int)val("SELECT COUNT(*) FROM job_runs WHERE job = 'ical'"));
}

/* ---------- Health and alerts ---------- */

function test_public_health_address_says_only_ok_or_problem(): void
{
    act_as(null);
    op_all_jobs_ok();
    $r = http('GET', '/_system/health');
    assert_eq([200, "ok\n"], [$r['status'], $r['body']]);
    q("UPDATE job_runs SET finished_at = ? WHERE job = 'frequent'", [op_ago(30)]);
    $r = http('GET', '/_system/health');
    assert_eq([503, "problem\n"], [$r['status'], $r['body']]);
}

function test_stopped_job_alerts_super_admins_once_a_day(): void
{
    op_admin();
    owner_of(make_property());
    op_all_jobs_ok();
    run_ical_job();
    assert_eq(0, count($GLOBALS['__mail']), 'no alert when all is well');
    q("UPDATE job_runs SET finished_at = ? WHERE job = 'frequent'", [op_ago(30)]);
    run_ical_job();
    assert_eq(['boss@tdd.test'], array_column($GLOBALS['__mail'], 'to'), 'only super admins');
    assert_contains('Holds, payments and emails', $GLOBALS['__mail'][0]['subject']);
    assert_contains('/admin/health', $GLOBALS['__mail'][0]['html']);
    run_ical_job();
    assert_eq(1, count($GLOBALS['__mail']), 'not every 15 minutes');
    q('UPDATE health_alerts SET alerted_at = ?', [op_ago(1441)]);
    run_ical_job();
    assert_eq(2, count($GLOBALS['__mail']), 'again after a day');
    run_frequent_jobs();
    assert_eq(0, (int)val('SELECT COUNT(*) FROM health_alerts'), 'cleared once it runs again');
    q("UPDATE job_runs SET finished_at = ? WHERE job = 'frequent'", [op_ago(30)]);
    run_ical_job();
    assert_eq(3, count($GLOBALS['__mail']), 'a new problem alerts at once');
}

function test_health_checks_find_problems(): void
{
    [$p, $rt] = pay_fixture();
    op_all_jobs_ok();
    $b = pay_hold($p, $rt);
    p0_crash(fn() => ph_notify($b));
    q('UPDATE payments SET updated_at = ?', [op_ago(20)]);
    insert('email_log', ['property_id' => $p['id'], 'to_email' => 'a@b.test', 'template' => 't', 'subject' => 's', 'html' => 'h', 'status' => 'failed', 'created_at' => now()]);
    insert('email_log', ['property_id' => $p['id'], 'to_email' => 'a@b.test', 'template' => 't', 'subject' => 's', 'html' => 'h', 'status' => 'queued', 'created_at' => op_ago(40)]);
    $c = health_checks();
    assert_eq(['bad', 'warn', 'warn', 'ok', 'ok', 'warn'], [$c['payments_stuck'][1], $c['mail_failed'][1], $c['mail_waiting'][1], $c['migrations'][1], $c['storage'][1], $c['rates'][1]]);
    $keep = getenv('MAIL_DRIVER');
    putenv('MAIL_DRIVER=log');
    try { assert_eq('bad', health_checks()['mail'][1]); } finally { putenv("MAIL_DRIVER=$keep"); }
    act_as(op_admin());
    $body = http('GET', '/admin/health')['body'];
    assert_contains('1 payment(s) arrived', $body);
    assert_contains('/_system/health', $body);
    assert_contains('The system needs attention', http('GET', '/admin')['body']);
}
