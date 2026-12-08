<?php
declare(strict_types=1);

// TDD billing: one monthly statement per property (monthly fee and/or commission). TDD never touches guest money;
// statements are what the property owes TDD.
// - A booking is billed in the month the guest checks out (after the stay), at its frozen commission_rate_snapshot.
// - Base: total excl. service charge and VAT (plan default) or incl.; only the plan's sources (website + manual by default).
// - A booking cancelled after its statement was issued gets a credit line on the next statement.
// - Generating again never duplicates: drafts are recalculated, issued statements are never changed.

const STATEMENT_STATUSES = ['draft' => 'Draft', 'issued' => 'Issued', 'paid' => 'Paid', 'void' => 'Void'];
const STATEMENT_DUE_DAYS = 14;
const BILLABLE_STATUSES = ['confirmed', 'checked_in', 'checked_out', 'no_show'];

function platform_setting(string $name, string $default = ''): string
{
    $v = val('SELECT value FROM platform_settings WHERE name = ?', [$name]);
    return $v === false || $v === null ? $default : (string)$v;
}

function set_platform_setting(string $name, string $value): void
{
    q('INSERT INTO platform_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [$name, $value]);
}

function plan_sources(array $plan): array { return array_values(array_filter(explode(',', (string)($plan['commission_sources'] ?? 'website,manual')))); }

function commission_base_cents(array $b, array $plan): int
{
    if (($plan['commission_base'] ?? 'excl_tax') === 'incl_tax') return to_cents($b['total']);
    $taxes = to_cents($b['service_charge'] ?? '0') + to_cents($b['vat'] ?? '0');
    $pb = json_decode((string)($b['price_breakdown'] ?? ''), true) ?: [];
    // Price override: the taxes were worked out on the engine price, so scale them to the agreed total.
    if ($b['override_reason'] && isset($pb['engine_total']) && to_cents($pb['engine_total']) > 0) $taxes = (int)round($taxes * to_cents($b['total']) / to_cents($pb['engine_total']));
    return max(0, to_cents($b['total']) - $taxes);
}

function month_bounds(string $month): array { return [$month . '-01 00:00:00', date('Y-m-01 00:00:00', strtotime($month . '-01 +1 month'))]; }

/** Creates (or recalculates, while still a draft) the statement of one property for 'YYYY-MM'. Returns it, or null without a plan. */
function generate_statement(array $p, string $month): ?array
{
    $st = row('SELECT * FROM statements WHERE property_id = ? AND period_month = ?', [$p['id'], $month]);
    if ($st && $st['status'] !== 'draft') return $st;
    $plan = $p['plan_id'] ? row('SELECT * FROM plans WHERE id = ?', [$p['plan_id']]) : null;
    if (!$plan && !$st) return null;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (!$st) {
            $id = insert('statements', ['property_id' => $p['id'], 'period_month' => $month, 'plan_snapshot' => e_json($plan), 'currency' => 'LKR', // statements are always in LKR
                'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
            $st = row('SELECT * FROM statements WHERE id = ?', [$id]);
            log_activity('statement.generated', ['property_id' => (int)$p['id'], 'user_id' => current_user()['id'] ?? null, 'entity_type' => 'statement', 'entity_id' => $id, 'meta' => ['period' => $month]]);
        }
        $plan = json_decode((string)$st['plan_snapshot'], true) ?: [];
        q("DELETE FROM statement_lines WHERE property_id = ? AND statement_id = ? AND kind IN ('booking', 'cancellation')", [$p['id'], $st['id']]);
        if (in_array($plan['billing_type'] ?? '', ['commission', 'hybrid'], true)) {
            [$a, $z] = month_bounds($month);
            $src = plan_sources($plan) ?: ['none'];
            $in = implode(',', array_fill(0, count($src), '?'));
            $st_in = implode(',', array_fill(0, count(BILLABLE_STATUSES), '?'));
            $list = rows("SELECT b.* FROM bookings b WHERE b.property_id = ? AND b.check_out >= ? AND b.check_out < ? AND b.status IN ($st_in) AND b.source IN ($in)
                AND b.commission_rate_snapshot IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM statement_lines l JOIN statements s ON s.id = l.statement_id AND s.property_id = l.property_id
                    WHERE l.property_id = b.property_id AND l.booking_id = b.id AND l.kind = 'booking' AND s.status <> 'void' AND s.id <> ?)
                ORDER BY b.check_out, b.id", array_merge([$p['id'], substr($a, 0, 10), substr($z, 0, 10)], BILLABLE_STATUSES, $src, [$st['id']]));
            foreach ($list as $b) {
                $base = commission_base_cents($b, $plan);
                insert('statement_lines', ['property_id' => $p['id'], 'statement_id' => $st['id'], 'kind' => 'booking', 'booking_id' => $b['id'], 'reference' => $b['reference'],
                    'description' => $b['guest_name'] . ' · ' . nice_date($b['check_in']) . ' → ' . nice_date($b['check_out']),
                    'base' => from_cents($base), 'rate' => $b['commission_rate_snapshot'], 'amount' => from_cents(percent_of($base, $b['commission_rate_snapshot'])), 'created_at' => now()]);
            }
        }
        // Credits for bookings billed on an issued/paid statement and cancelled since.
        $credits = rows("SELECT l.*, b.guest_name FROM statement_lines l JOIN statements s ON s.id = l.statement_id AND s.property_id = l.property_id
            JOIN bookings b ON b.id = l.booking_id AND b.property_id = l.property_id
            WHERE l.property_id = ? AND l.kind = 'booking' AND s.status IN ('issued', 'paid') AND s.id <> ? AND b.status = 'cancelled'
            AND NOT EXISTS (SELECT 1 FROM statement_lines c JOIN statements s2 ON s2.id = c.statement_id AND s2.property_id = c.property_id
                WHERE c.property_id = l.property_id AND c.booking_id = l.booking_id AND c.kind = 'cancellation' AND s2.status <> 'void' AND s2.id <> ?)", [$p['id'], $st['id'], $st['id']]);
        foreach ($credits as $c) {
            insert('statement_lines', ['property_id' => $p['id'], 'statement_id' => $st['id'], 'kind' => 'cancellation', 'booking_id' => $c['booking_id'], 'reference' => $c['reference'],
                'description' => 'Cancelled after billing: ' . $c['guest_name'], 'base' => from_cents(-to_cents($c['base'])), 'rate' => $c['rate'], 'amount' => from_cents(-to_cents($c['amount'])), 'created_at' => now()]);
        }
        $st = recalc_statement($st);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $st;
}

function recalc_statement(array $st): array
{
    $plan = json_decode((string)$st['plan_snapshot'], true) ?: [];
    $fee = in_array($plan['billing_type'] ?? '', ['monthly', 'hybrid'], true) ? to_cents($plan['monthly_fee_lkr'] ?? '0') : 0;
    $t = row("SELECT COALESCE(SUM(CASE WHEN kind = 'booking' THEN base END), 0) AS base, COALESCE(SUM(CASE WHEN kind = 'booking' THEN amount END), 0) AS commission,
        COALESCE(SUM(CASE WHEN kind <> 'booking' THEN amount END), 0) AS adj FROM statement_lines WHERE property_id = ? AND statement_id = ?", [$st['property_id'], $st['id']]);
    $total = $fee + to_cents($t['commission']) + to_cents($t['adj']);
    update_where('statements', ['monthly_fee' => from_cents($fee), 'commission_base' => $t['base'], 'commission_rate' => $plan['commission_percent'] ?? null,
        'commission_amount' => $t['commission'], 'adjustments' => $t['adj'], 'total_due' => from_cents($total), 'updated_at' => now()], 'id = ? AND property_id = ?', [$st['id'], $st['property_id']]);
    return row('SELECT * FROM statements WHERE id = ?', [$st['id']]);
}

function add_statement_adjustment(array $st, string $amount, string $reason, ?int $userId): array
{
    if ($st['status'] !== 'draft') throw new RuntimeException('Only draft statements can be changed.');
    insert('statement_lines', ['property_id' => $st['property_id'], 'statement_id' => $st['id'], 'kind' => 'manual', 'description' => mb_substr($reason, 0, 255),
        'amount' => $amount, 'created_by' => $userId, 'created_at' => now()]);
    log_activity('statement.adjusted', ['property_id' => (int)$st['property_id'], 'entity_type' => 'statement', 'entity_id' => (int)$st['id'], 'meta' => ['amount' => $amount, 'reason' => $reason]]);
    return recalc_statement($st);
}

function remove_statement_adjustment(array $st, int $lineId): array
{
    if ($st['status'] !== 'draft') throw new RuntimeException('Only draft statements can be changed.');
    q("DELETE FROM statement_lines WHERE id = ? AND property_id = ? AND statement_id = ? AND kind = 'manual'", [$lineId, $st['property_id'], $st['id']]);
    log_activity('statement.adjustment_removed', ['property_id' => (int)$st['property_id'], 'entity_type' => 'statement', 'entity_id' => (int)$st['id'], 'meta' => ['line' => $lineId]]);
    return recalc_statement($st);
}

function next_statement_number(string $month): string
{
    $prefix = 'TDD-ST-' . substr($month, 2, 2) . substr($month, 5, 2) . '-';
    $last = val('SELECT number FROM statements WHERE number LIKE ? ORDER BY number DESC LIMIT 1', [$prefix . '%']);
    return $prefix . str_pad((string)((int)($last ? substr($last, -4) : 0) + 1), 4, '0', STR_PAD_LEFT);
}

function issue_statement(array $st): array
{
    if ($st['status'] !== 'draft') return $st;
    $st = recalc_statement($st);
    update_where('statements', ['status' => 'issued', 'number' => next_statement_number($st['period_month']), 'issued_at' => now(),
        'due_at' => date('Y-m-d H:i:s', time() + STATEMENT_DUE_DAYS * 86400), 'updated_at' => now()], 'id = ? AND property_id = ?', [$st['id'], $st['property_id']]);
    $st = row('SELECT * FROM statements WHERE id = ?', [$st['id']]);
    log_activity('statement.issued', ['property_id' => (int)$st['property_id'], 'entity_type' => 'statement', 'entity_id' => (int)$st['id'], 'meta' => ['number' => $st['number'], 'total' => $st['total_due']]]);
    $p = row('SELECT * FROM properties WHERE id = ?', [$st['property_id']]);
    $owners = array_column(rows("SELECT u.email FROM property_users pu JOIN users u ON u.id = pu.user_id WHERE pu.property_id = ? AND pu.role = 'owner'", [$p['id']]), 'email');
    if (!$owners && ($c = property_contact_email($p))) $owners = [$c];
    $html = statement_email_html($st, $p);
    foreach (array_unique($owners) as $to) {
        $id = insert('email_log', ['property_id' => $p['id'], 'to_email' => $to, 'template' => 'statement_issued', 'subject' => 'Your TDD statement ' . $st['number'],
            'html' => $html, 'from_name' => 'The Difference Digital', 'attach_voucher' => 0, 'attach_statement_id' => $st['id'], 'status' => 'queued', 'attempts' => 0,
            'next_attempt_at' => now(), 'created_at' => now()]);
        send_queued_email($id);
    }
    return $st;
}

function statement_email_html(array $st, array $p): string
{
    return '<div style="font-family:Arial,sans-serif;color:#10261a;max-width:560px;margin:auto"><div style="background:#0E4A2F;color:#fff;padding:18px 22px;border-radius:18px 18px 0 0;font-weight:800">The Difference Digital</div>'
        . '<div style="background:#fff;padding:22px;border:1px solid #e3eadf;border-top:0;border-radius:0 0 18px 18px"><h1 style="font-size:19px;margin:0 0 8px">Statement ' . h($st['number']) . '</h1>'
        . '<p>Hello ' . h($p['name']) . ', your statement for ' . h(date('F Y', strtotime($st['period_month'] . '-01'))) . ' is attached.</p>'
        . '<p style="font-size:18px"><b>Total due: ' . h(money($st['total_due'], $st['currency'])) . '</b><br><span style="color:#5b6b60">Please pay by ' . h(nice_date($st['due_at'])) . ' by bank transfer, quoting ' . h($st['number']) . '.</span></p>'
        . '<p><a href="' . h(app_url('/dashboard/billing/' . $st['id'])) . '" style="background:#D4F26A;color:#10261a;padding:11px 20px;border-radius:999px;text-decoration:none;font-weight:800">View statement</a></p></div></div>';
}

function mark_statement_paid(array $st, string $reference): array
{
    if ($st['status'] !== 'issued') return $st;
    update_where('statements', ['status' => 'paid', 'paid_at' => now(), 'payment_reference' => mb_substr($reference, 0, 100), 'updated_at' => now()], 'id = ? AND property_id = ?', [$st['id'], $st['property_id']]);
    log_activity('statement.paid', ['property_id' => (int)$st['property_id'], 'entity_type' => 'statement', 'entity_id' => (int)$st['id'], 'meta' => ['number' => $st['number'], 'reference' => $reference]]);
    return row('SELECT * FROM statements WHERE id = ?', [$st['id']]);
}

function void_statement(array $st, string $reason): array
{
    if (!in_array($st['status'], ['draft', 'issued'], true)) return $st;
    update_where('statements', ['status' => 'void', 'notes' => trim(($st['notes'] ?? '') . "\nVoid: " . $reason), 'updated_at' => now()], 'id = ? AND property_id = ?', [$st['id'], $st['property_id']]);
    log_activity('statement.void', ['property_id' => (int)$st['property_id'], 'entity_type' => 'statement', 'entity_id' => (int)$st['id'], 'meta' => ['number' => $st['number'], 'reason' => $reason]]);
    return row('SELECT * FROM statements WHERE id = ?', [$st['id']]);
}

function statement_is_overdue(array $st, int $days = 0): bool
{
    return $st['status'] === 'issued' && $st['due_at'] && strtotime($st['due_at']) + $days * 86400 < time();
}

function statement_status_badge(array $st): string
{
    if (statement_is_overdue($st)) return badge('Overdue', 'err');
    return badge(STATEMENT_STATUSES[$st['status']] ?? $st['status'], ['paid' => 'ok', 'issued' => 'warn', 'void' => ''][$st['status']] ?? '');
}

// Statements more than 30 days past due (warning banner; booking page suspended only if the platform setting is on).
function property_overdue_statements(int $pid): array
{
    return rows("SELECT * FROM statements WHERE property_id = ? AND status = 'issued' AND due_at < ?", [$pid, date('Y-m-d H:i:s', time() - 30 * 86400)]);
}

function booking_page_suspended(array $p): bool
{
    return platform_setting('suspend_overdue_booking_pages', '0') === '1' && property_overdue_statements((int)$p['id']);
}

function statement_lines(array $st): array
{
    return rows('SELECT * FROM statement_lines WHERE property_id = ? AND statement_id = ? ORDER BY FIELD(kind, \'booking\', \'cancellation\', \'manual\'), id', [$st['property_id'], $st['id']]);
}

function statement_pdf(array $st, array $p): string
{
    $cur = $st['currency'];
    $lines = statement_lines($st);
    $book = array_map(fn($l) => [$l['reference'], $l['description'], money($l['base'], $cur), pct($l['rate']), money($l['amount'], $cur)], array_filter($lines, fn($l) => $l['kind'] === 'booking'));
    $adj = array_map(fn($l) => [$l['kind'] === 'cancellation' ? 'Credit' : 'Adjustment', ($l['reference'] ? $l['reference'] . ' · ' : '') . $l['description'], money($l['amount'], $cur)], array_filter($lines, fn($l) => $l['kind'] !== 'booking'));
    $summary = [['Monthly fee', money($st['monthly_fee'], $cur)], ['Commission (' . count($book) . ' bookings, base ' . money($st['commission_base'], $cur) . ')', money($st['commission_amount'], $cur)],
        ['Adjustments', money($st['adjustments'], $cur)], ['TOTAL DUE', money($st['total_due'], $cur)]];
    $plan = json_decode((string)$st['plan_snapshot'], true) ?: [];
    return table_pdf('Statement ' . ($st['number'] ?: '(draft)'), 'The Difference Digital · ' . $p['name'] . ' · ' . date('F Y', strtotime($st['period_month'] . '-01'))
        . ($st['due_at'] ? ' · due ' . nice_date($st['due_at']) : ''), [
        ['Summary — plan: ' . ($plan['name'] ?? '-'), ['Item', 'Amount'], $summary],
        ['Bookings', ['Reference', 'Guest / stay', 'Base', 'Rate', 'Commission'], array_values($book)],
        ['Credits and adjustments', ['Type', 'Description', 'Amount'], array_values($adj)],
        ['Payment', ['How to pay'], [['Bank transfer to The Difference Digital. Quote ' . ($st['number'] ?: 'the statement number') . ' as the reference.']]],
    ]);
}

// Cron (daily, safe to repeat): drafts for last month for every property on a plan.
function generate_all_statements(?string $month = null): int
{
    $month ??= date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
    $n = 0;
    foreach (rows('SELECT * FROM properties WHERE plan_id IS NOT NULL ORDER BY id') as $p) if (generate_statement($p, $month)) $n++;
    return $n;
}

function run_daily_jobs(): string
{
    $s = stats_rebuild_all();
    $n = generate_all_statements();
    $fx = refresh_exchange_rates();
    return "stats rebuilt for $s properties; statements drafted/refreshed: $n; exchange rates updated: $fx";
}
