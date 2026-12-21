<?php
declare(strict_types=1);

// Session 5: reports (occupancy, ADR, RevPAR, stay vs booking date) and TDD billing statements.

function rep_fixture(array $o = []): array
{
    $p = make_property(['slug' => 'rep-stay', 'name' => 'Rep Stay', 'code' => 'REP', 'email' => 'owner@rep.test'] + $o);
    $rt = make_room_type($p, 'Room');
    $u1 = make_unit($p, $rt, 'R1');
    $u2 = make_unit($p, $rt, 'R2');
    return [$p, $rt, $u1, $u2];
}

function rep_book(array $p, int $rt, string $in, string $out, int $rooms = 1, ?array $override = null): array
{
    [$search, $err] = validate_search($p, ['check_in' => $in, 'check_out' => $out, 'adults' => (string)(2 * $rooms), 'children' => '0']);
    if ($err) fail_test(implode(' ', $err));
    return create_manual_booking(row('SELECT * FROM properties WHERE id = ?', [$p['id']]), $search, [$rt => $rooms],
        ['name' => 'Guest', 'email' => 'g@example.com', 'phone' => '+94 770000000', 'country' => 'Germany', 'special_requests' => null], $override);
}

function month_after(int $n): string { return date('Y-m', strtotime(date('Y-m-01') . " +$n month")); }

function test_occupancy_adr_revpar_with_maintenance_and_multi_room(): void
{
    [$p, $rt, $u1] = rep_fixture();
    $m = month_after(2);
    $from = "$m-01";
    $to = date('Y-m-t', strtotime($from));
    $days = (int)date('t', strtotime($from));
    block_dates((int)$p['id'], [$u1], "$m-20", "$m-21", 'maintenance', null);   // 2 unit-nights out
    block_dates((int)$p['id'], [$u1], "$m-25", "$m-25", 'owner_block', null);   // still available by default
    rep_book($p, $rt, "$m-05", "$m-07", 2);                                    // 2 rooms × 2 nights
    $r = report_data($p, $from, $to);
    $avail = 2 * $days - 2;
    assert_eq($avail, $r['kpi']['room_nights_available']);
    assert_eq(4, $r['kpi']['room_nights_sold']);
    assert_eq('40000.00', cents_out($r['kpi']['room_revenue']));
    assert_eq('10000.00', cents_out($r['kpi']['adr']));
    assert_eq(from_cents((int)round(4000000 / $avail)), cents_out($r['kpi']['revpar']));
    assert_eq(1, $r['kpi']['bookings']);
    // With "exclude owner blocks" the owner-blocked night is not available either.
    q('UPDATE properties SET report_exclude_owner_blocks = 1 WHERE id = ?', [$p['id']]);
    $p = row('SELECT * FROM properties WHERE id = ?', [$p['id']]);
    stats_rebuild((int)$p['id'], $from, add_days($to, 1));
    assert_eq($avail - 1, report_data($p, $from, $to)['kpi']['room_nights_available']);
}

function test_month_spanning_stay_splits_by_night_rate_and_booking_date_counts_all(): void
{
    [$p, $rt] = rep_fixture(['vat_percent' => '18.00']);
    $m = month_after(2);
    $last = date('Y-m-t', strtotime("$m-01"));
    make_season($p, $rt, $last, $last, '15000.00');                 // last night of the month is high season
    $b = rep_book($p, $rt, $last, add_days($last, 2));              // 1 night in month m, 1 night in m+1
    assert_eq('29500.00', $b['total'], '(15,000 + 10,000) + 18% VAT');
    $r = report_data($p, "$m-01", $last, 'stay');
    assert_eq('15000.00', cents_out($r['kpi']['room_revenue']));
    assert_eq(1, $r['kpi']['room_nights_sold']);
    assert_eq('2700.00', cents_out($r['kpi']['vat']), 'VAT split with the night');
    $next = report_data($p, add_days($last, 1), date('Y-m-t', strtotime(add_days($last, 1))), 'stay');
    assert_eq('10000.00', cents_out($next['kpi']['room_revenue']));
    $today = property_today($p);
    $bd = report_data($p, add_days($today, -1), add_days($today, 1), 'booking');
    assert_eq('25000.00', cents_out($bd['kpi']['room_revenue']), 'booking date: whole booking today');
    assert_eq('29500.00', cents_out($bd['kpi']['total']));
    assert_eq('0.00', cents_out(report_data($p, "$m-01", $last, 'booking')['kpi']['room_revenue']));
}

function test_cancelled_and_noshow_rules(): void
{
    [$p, $rt] = rep_fixture();
    $m = month_after(1);
    $b = rep_book($p, $rt, "$m-10", "$m-12");
    cancel_booking($b, 'property', 'test');
    $c = rep_book($p, $rt, "$m-14", "$m-15");
    record_payment($c, '3000.00', 'cash', null, null);
    q("UPDATE bookings SET status = 'no_show' WHERE id = ?", [$c['id']]);
    stats_refresh_booking($c);
    $r = report_data($p, "$m-01", date('Y-m-t', strtotime("$m-01")));
    assert_eq('3000.00', cents_out($r['kpi']['total']), 'no-show counts the paid amount only');
    assert_eq(0, $r['kpi']['room_nights_sold']);
    assert_eq(1, report_data($p, add_days(property_today($p), -1), add_days(property_today($p), 1))['kpi']['cancellations']);
}

function test_override_price_scales_room_revenue(): void
{
    [$p, $rt] = rep_fixture();
    $m = month_after(1);
    rep_book($p, $rt, "$m-10", "$m-12", 1, ['total' => '15000.00', 'reason' => 'Friend rate']);
    $r = report_data($p, "$m-01", date('Y-m-t', strtotime("$m-01")));
    assert_eq('15000.00', cents_out($r['kpi']['room_revenue']));
}

function test_reports_page_exports_and_permissions(): void
{
    [$p, $rt] = rep_fixture();
    rep_book($p, $rt, add_days(date('Y-m-d'), 3), add_days(date('Y-m-d'), 5));
    act_as(owner_of($p), $p);
    $res = http('GET', '/dashboard/reports?preset=next_30');
    assert_status(200, $res);
    assert_contains('Occupancy', $res['body']);
    $csv = http('GET', '/dashboard/reports?preset=next_30&export=csv&section=source');
    assert_contains('text/csv', $csv['headers']['Content-Type']);
    assert_contains('Manual', $csv['body']);
    $pdf = http('GET', '/dashboard/reports?preset=next_30&export=pdf&section=overview');
    assert_true(str_starts_with($pdf['body'], '%PDF'));
    $front = make_user();
    add_member($p, $front, 'front_desk');
    act_as($front, $p);
    assert_status(403, http('GET', '/dashboard/reports'));
    assert_status(403, http('GET', '/dashboard/billing'));
}

function test_reports_are_tenant_scoped(): void
{
    [$p, $rt] = rep_fixture();
    rep_book($p, $rt, add_days(date('Y-m-d'), 3), add_days(date('Y-m-d'), 5));
    $other = make_property(['slug' => 'other-rep', 'code' => 'ORP']);
    make_unit($other, make_room_type($other, 'X'), 'X1');
    act_as(owner_of($other), $other);
    $csv = http('GET', '/dashboard/reports?preset=next_30&export=csv&section=source');
    assert_not_contains('Manual', $csv['body']);
}

/* ---------- Billing ---------- */

// Billing bookings check in in 10 days and out in 11: they are billed in the check-out month.
function bill_month(): string { return substr(add_days(date('Y-m-d'), 11), 0, 7); }
function bill_next(): string { return date('Y-m', strtotime(bill_month() . '-01 +1 month')); }

function bill_fixture(string $base = 'excl_tax', string $type = 'commission', string $fee = '0'): array
{
    $plan = insert('plans', ['name' => 'Growth', 'billing_type' => $type, 'monthly_fee_lkr' => $type === 'commission' ? null : $fee, 'commission_percent' => '10.00',
        'commission_base' => $base, 'commission_sources' => 'website,manual', 'created_at' => now(), 'updated_at' => now()]);
    [$p, $rt] = rep_fixture(['vat_percent' => '18.00', 'plan_id' => $plan]);
    return [$p, $rt, $plan];
}

function test_commission_uses_snapshot_rate_and_excludes_taxes_and_ota(): void
{
    [$p, $rt, $plan] = bill_fixture();
    $b = rep_book($p, $rt, add_days(date('Y-m-d'), 10), add_days(date('Y-m-d'), 11));
    assert_eq('10.00', $b['commission_rate_snapshot']);
    $ota = rep_book($p, $rt, add_days(date('Y-m-d'), 9), add_days(date('Y-m-d'), 10));
    if (substr($ota['check_out'], 0, 7) !== bill_month()) {
        // Other month: still make it OTA, or later statements pick it up as an unbilled booking.
        q("UPDATE bookings SET source = 'ota' WHERE id = ?", [$ota['id']]);
        $ota = rep_book($p, $rt, add_days(date('Y-m-d'), 11), add_days(date('Y-m-d'), 12));
    }
    q("UPDATE bookings SET source = 'ota' WHERE id = ?", [$ota['id']]);
    q("UPDATE plans SET commission_percent = 25.00 WHERE id = ?", [$plan]);   // later change: past bookings keep 10%
    $st = generate_statement($p, bill_month());
    $lines = statement_lines($st);
    assert_eq(1, count($lines), 'OTA booking excluded');
    assert_eq('10000.00', $lines[0]['base'], '11,800 total minus VAT');
    assert_eq('1000.00', $lines[0]['amount']);
    assert_eq('1000.00', $st['total_due']);
}

function test_commission_including_taxes_and_hybrid_fee(): void
{
    [$p, $rt] = bill_fixture('incl_tax', 'hybrid', '5000.00');
    rep_book($p, $rt, add_days(date('Y-m-d'), 10), add_days(date('Y-m-d'), 11));
    $st = generate_statement($p, bill_month());
    assert_eq('1180.00', $st['commission_amount']);
    assert_eq('5000.00', $st['monthly_fee']);
    assert_eq('6180.00', $st['total_due']);
}

function test_statement_generation_is_idempotent_and_drafts_refresh(): void
{
    [$p, $rt] = bill_fixture();
    $b = rep_book($p, $rt, add_days(date('Y-m-d'), 10), add_days(date('Y-m-d'), 11));
    generate_statement($p, bill_month());
    generate_statement($p, bill_month());
    assert_eq(1, (int)val('SELECT COUNT(*) FROM statements'));
    assert_eq(1, (int)val('SELECT COUNT(*) FROM statement_lines'));
    cancel_booking($b, 'property', 'x');                              // cancelled before issue: drops off the draft
    $st = generate_statement($p, bill_month());
    assert_eq('0.00', $st['total_due']);
    assert_eq(0, (int)val('SELECT COUNT(*) FROM statement_lines'));
}

function test_issue_numbers_emails_pdf_and_late_cancellation_credit(): void
{
    [$p, $rt] = bill_fixture();
    $owner = owner_of($p);
    $b = rep_book($p, $rt, add_days(date('Y-m-d'), 10), add_days(date('Y-m-d'), 11));
    $st = generate_statement($p, bill_month());
    $st = add_statement_adjustment($st, '-200.00', 'Welcome discount', null);
    assert_eq('800.00', $st['total_due']);
    $GLOBALS['__mail'] = [];
    $st = issue_statement($st);
    assert_eq('issued', $st['status']);
    assert_eq('TDD-ST-' . substr(bill_month(), 2, 2) . substr(bill_month(), 5, 2) . '-0001', $st['number']);
    $mail = $GLOBALS['__mail'][0];
    assert_eq($owner['email'], $mail['to']);
    assert_true(str_starts_with($mail['attachments'][0][2], '%PDF'));
    assert_eq($st, generate_statement($p, bill_month()), 'issued statement never changes');
    assert_throws(fn() => add_statement_adjustment($st, '1.00', 'late', null));

    cancel_booking($b, 'guest', 'changed plans');
    $next = generate_statement($p, bill_next());
    $credit = array_values(array_filter(statement_lines($next), fn($l) => $l['kind'] === 'cancellation'));
    assert_eq(1, count($credit));
    assert_eq('-1000.00', $credit[0]['amount']);
    generate_statement($p, bill_next());
    assert_eq(1, (int)val("SELECT COUNT(*) FROM statement_lines WHERE kind = 'cancellation'"), 'credit only once');

    $st = mark_statement_paid($st, 'BOC-778812');
    assert_eq('paid', $st['status']);
}

function test_overdue_flag_banner_and_optional_suspension(): void
{
    [$p, $rt] = bill_fixture();
    rep_book($p, $rt, add_days(date('Y-m-d'), 10), add_days(date('Y-m-d'), 11));
    $st = issue_statement(generate_statement($p, bill_month()));
    q('UPDATE statements SET due_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 31 * 86400), $st['id']]);
    assert_true(statement_is_overdue(row('SELECT * FROM statements WHERE id = ?', [$st['id']])));
    act_as(owner_of($p), $p);
    assert_contains('more than 30 days overdue', http('GET', '/dashboard')['body']);
    assert_contains('Check availability', http('GET', '/rep-stay')['body'], 'setting off: page stays open');
    set_platform_setting('suspend_overdue_booking_pages', '1');
    assert_contains('Online booking is not available right now', http('GET', '/rep-stay')['body']);
}

function test_billing_pages_tenant_isolation_and_drafts_hidden(): void
{
    [$p, $rt] = bill_fixture();
    rep_book($p, $rt, add_days(date('Y-m-d'), 10), add_days(date('Y-m-d'), 11));
    $draft = generate_statement($p, bill_month());
    act_as(owner_of($p), $p);
    assert_status(404, http('GET', '/dashboard/billing/' . $draft['id']), 'drafts are not shown to properties');
    $st = issue_statement($draft);
    assert_status(200, http('GET', '/dashboard/billing/' . $st['id']));
    assert_true(str_starts_with(http('GET', '/dashboard/billing/' . $st['id'] . '/pdf')['body'], '%PDF'));
    $other = make_property(['slug' => 'other-bill', 'code' => 'OBL']);
    act_as(owner_of($other), $other);
    assert_status(404, http('GET', '/dashboard/billing/' . $st['id']));
    assert_status(404, http('GET', '/dashboard/billing/' . $st['id'] . '/pdf'));
    assert_not_contains($st['number'], http('GET', '/dashboard/billing')['body']);
}

function test_admin_billing_flow(): void
{
    [$p, $rt] = bill_fixture();
    rep_book($p, $rt, add_days(date('Y-m-d'), 10), add_days(date('Y-m-d'), 11));
    act_as(make_user(['is_super_admin' => 1]));
    $st = generate_statement($p, bill_month());
    assert_status(200, http('GET', '/admin/billing'));
    http('POST', '/admin/billing/' . $st['id'], ['do' => 'adjust', 'amount' => '-100', 'reason' => 'Goodwill']);
    assert_eq('900.00', val('SELECT total_due FROM statements WHERE id = ?', [$st['id']]));
    http('POST', '/admin/billing/' . $st['id'], ['do' => 'issue']);
    assert_eq('issued', val('SELECT status FROM statements WHERE id = ?', [$st['id']]));
    http('POST', '/admin/billing/' . $st['id'], ['do' => 'paid', 'reference' => 'TT-1']);
    assert_eq('paid', val('SELECT status FROM statements WHERE id = ?', [$st['id']]));
    act_as(owner_of($p), $p);
    assert_status(403, http('GET', '/admin/billing'));
}

function test_daily_job_runs_and_generates_last_month(): void
{
    [$p] = bill_fixture();
    $out = run_daily_jobs();
    assert_contains('statements drafted/refreshed: 1', $out);
    assert_eq(date('Y-m', strtotime(date('Y-m-01') . ' -1 month')), val('SELECT period_month FROM statements'));
    run_daily_jobs();
    assert_eq(1, (int)val('SELECT COUNT(*) FROM statements'));
}

function test_booking_is_billed_in_its_check_out_month(): void
{
    [$p, $rt] = bill_fixture();
    $m = month_after(2);
    $last = date('Y-m-t', strtotime("$m-01"));
    rep_book($p, $rt, add_days($last, -1), add_days($last, 1));      // checks out on the 1st of the next month
    assert_eq(0, count(statement_lines(generate_statement($p, $m))));
    assert_eq(1, count(statement_lines(generate_statement($p, substr(add_days($last, 1), 0, 7)))));
}
