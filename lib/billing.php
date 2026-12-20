<?php
declare(strict_types=1);

// Platform billing: one monthly statement per property (monthly fee and/or commission). Guest money never passes through here;
// statements are what the property owes The Difference Digital, which runs the platform.
// - A booking is billed in the month the guest checks out (after the stay), at its frozen commission_rate_snapshot.
// - Base: total excl. service charge and VAT (plan default) or incl.; only the plan's sources (website by default, never OTA).
// - Amounts are in the property's currency. Anything converted keeps its rate on the line.
// - A booking cancelled, refunded or repriced after its statement was issued gets a credit/correction line on the next statement.
// - Generating again never duplicates: drafts are recalculated, issued statements are never changed.

const STATEMENT_STATUSES = ['draft' => 'Draft', 'issued' => 'Issued', 'paid' => 'Paid', 'void' => 'Void'];
const STATEMENT_LINE_KINDS = ['booking' => 'Commission', 'cancellation' => 'Credit', 'correction' => 'Correction', 'manual' => 'Adjustment', 'dispute' => 'Dispute credit'];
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

// Which bookings a plan charges commission on. OTA bookings (Airbnb, Booking.com …) never pay commission, whatever an old plan says.
function plan_sources(array $plan): array { return array_values(array_diff(array_filter(explode(',', (string)($plan['commission_sources'] ?? 'website,manual'))), ['ota'])); }

function plan_takes_commission(array $plan, string $source): bool
{
    return in_array($plan['billing_type'] ?? '', ['commission', 'hybrid'], true) && in_array($source, plan_sources($plan), true);
}

// Money given back on booking b: refunds of payments that counted, and chargebacks.
const BOOKING_REFUNDED_SQL = "(SELECT COALESCE(SUM(x.amount), 0) FROM payments x LEFT JOIN payments o ON o.id = x.refund_of_id AND o.property_id = x.property_id
    WHERE x.property_id = b.property_id AND x.booking_id = b.id AND ((x.status = 'refunded' AND o.status = 'success') OR x.status = 'chargedback'))";

/**
 * Commission base of a booking, in its own currency. A no-show counts only what the property kept; a refund takes off the refunded share
 * (not when the guest paid the full price again afterwards).
 */
function commission_base_cents(array $b, array $plan): int
{
    $total = to_cents($b['total']);
    if ($total <= 0) return 0;
    if (($plan['commission_base'] ?? 'excl_tax') === 'incl_tax') $base = $total;
    else {
        $taxes = to_cents($b['service_charge'] ?? '0') + to_cents($b['vat'] ?? '0');
        $pb = json_decode((string)($b['price_breakdown'] ?? ''), true) ?: [];
        // Price override: the taxes were worked out on the engine price, so scale them to the agreed total.
        if ($b['override_reason'] && isset($pb['engine_total']) && to_cents($pb['engine_total']) > 0) $taxes = (int)round($taxes * $total / to_cents($pb['engine_total']));
        $base = max(0, $total - $taxes);
    }
    $paid = max(0, to_cents($b['amount_paid']));
    if ($b['status'] === 'no_show') $kept = min($paid, $total);
    else {
        $refunded = to_cents($b['refunded_sum'] ?? val('SELECT ' . BOOKING_REFUNDED_SQL . ' FROM bookings b WHERE b.id = ? AND b.property_id = ?', [$b['id'], $b['property_id']]));
        $kept = $total - min($refunded, max(0, $total - $paid));
    }
    return $kept === $total ? $base : (int)round($base * $kept / $total);
}

function month_bounds(string $month): array { return [$month . '-01 00:00:00', date('Y-m-01 00:00:00', strtotime($month . '-01 +1 month'))]; }

// Rate for a statement, saved with it. Without a known rate nothing is billed (better than a wrong amount).
function statement_fx(string $from, string $to): ?string
{
    if ($from === $to) return null;
    $r = fx_rate($from, $to);
    if ($r === null) throw new RuntimeException("No exchange rate from $from to $to yet, so this statement can't be worked out.");
    return sprintf('%.8F', $r);
}

function fx_cents(int $cents, ?string $rate): int { return $rate === null ? $cents : (int)round($cents * (float)$rate); }

// The month's live statement, or its latest voided one when it has not been replaced.
function statement_for_month(int $pid, string $month): ?array
{
    return row("SELECT * FROM statements WHERE property_id = ? AND period_month = ? ORDER BY (status = 'void'), id DESC LIMIT 1", [$pid, $month]);
}

/**
 * Creates (or recalculates, while still a draft) the statement of one property for 'YYYY-MM'. Returns it, or null without a plan.
 * Statements are in the property's currency. A voided month stays void until $replaceVoid asks for a new one.
 * Besides the month's own bookings it picks up: bookings of earlier, already issued months that became billable late,
 * and the difference when a billed booking was cancelled, refunded or repriced since.
 */
function generate_statement(array $p, string $month, bool $replaceVoid = false): ?array
{
    $pid = (int)$p['id'];
    $st = statement_for_month($pid, $month);
    if ($st && $st['status'] === 'void' && $replaceVoid) $st = null;
    if ($st && $st['status'] !== 'draft') return $st;
    $plan = $p['plan_id'] ? row('SELECT * FROM plans WHERE id = ?', [$p['plan_id']]) : null;
    if (!$plan && !$st) return null;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (!$st) {
            $id = insert('statements', ['property_id' => $pid, 'period_month' => $month, 'plan_snapshot' => e_json($plan), 'currency' => $p['currency'],
                'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
            $st = row('SELECT * FROM statements WHERE id = ?', [$id]);
            log_activity('statement.generated', ['property_id' => $pid, 'user_id' => current_user()['id'] ?? null, 'entity_type' => 'statement', 'entity_id' => $id, 'meta' => ['period' => $month]]);
        }
        $sid = (int)$st['id'];
        // A draft follows the property's currency, unless amounts were already typed in by hand.
        $cur = $st['currency'];
        if ($cur !== $p['currency'] && !val("SELECT id FROM statement_lines WHERE property_id = ? AND statement_id = ? AND kind = 'manual' LIMIT 1", [$pid, $sid])) $cur = $p['currency'];
        $plan = json_decode((string)$st['plan_snapshot'], true) ?: [];
        $hasFee = in_array($plan['billing_type'] ?? '', ['monthly', 'hybrid'], true);
        update_where('statements', ['currency' => $cur, 'fee_fx_rate' => $hasFee ? statement_fx('LKR', $cur) : null], 'id = ? AND property_id = ?', [$sid, $pid]);
        q("DELETE FROM statement_lines WHERE property_id = ? AND statement_id = ? AND kind IN ('booking', 'cancellation', 'correction', 'dispute')", [$pid, $sid]);

        $line = fn(string $kind, array $b, string $text, int $base, int $src, ?string $fx, $rate, int $amount) => insert('statement_lines', [
            'property_id' => $pid, 'statement_id' => $sid, 'kind' => $kind, 'booking_id' => $b['id'], 'reference' => $b['reference'], 'description' => mb_substr($text, 0, 255),
            'base' => from_cents($base), 'src_base' => from_cents($src), 'fx_rate' => $fx, 'rate' => $rate, 'amount' => from_cents($amount), 'created_at' => now()]);

        // 1. Bookings never billed: this month's, and earlier ones that missed their own statement.
        [$a, $z] = month_bounds($month);
        $st_in = implode(',', array_fill(0, count(BILLABLE_STATUSES), '?'));
        $earlier = [];
        foreach (rows('SELECT b.*, ' . BOOKING_REFUNDED_SQL . " AS refunded_sum FROM bookings b WHERE b.property_id = ? AND b.check_out < ? AND b.status IN ($st_in)
            AND b.commission_rate_snapshot IS NOT NULL AND b.is_test = 0
            AND NOT EXISTS (SELECT 1 FROM statement_lines l JOIN statements s ON s.id = l.statement_id AND s.property_id = l.property_id
                WHERE l.property_id = b.property_id AND l.booking_id = b.id AND l.kind = 'booking' AND s.status <> 'void' AND s.id <> ?)
            ORDER BY b.check_out, b.id", array_merge([$pid, substr($z, 0, 10)], BILLABLE_STATUSES, [$sid])) as $b) {
            $bPlan = $plan;
            $late = $b['check_out'] < substr($a, 0, 10);
            if ($late) {
                // Judged by the plan of its own month. An open draft or an unreplaced void of that month keeps its bookings.
                $m = substr($b['check_out'], 0, 7);
                if (!array_key_exists($m, $earlier)) $earlier[$m] = statement_for_month($pid, $m);
                if ($own = $earlier[$m]) {
                    if (!in_array($own['status'], ['issued', 'paid'], true)) continue;
                    $bPlan = json_decode((string)$own['plan_snapshot'], true) ?: [];
                }
            }
            if (!plan_takes_commission($bPlan, (string)$b['source'])) continue;
            $src = commission_base_cents($b, $bPlan);
            $fx = statement_fx($b['currency'], $cur);
            $base = fx_cents($src, $fx);
            $text = ($late ? 'Late: ' : '') . $b['guest_name'] . ' · ' . nice_date($b['check_in']) . ' → ' . nice_date($b['check_out'])
                . ($b['status'] === 'no_show' ? ' · no-show' : '') . ($fx ? ' · ' . $b['currency'] . ' ' . from_cents($src) . ' at ' . (float)$fx : '');
            $line('booking', $b, $text, $base, $src, $fx, $b['commission_rate_snapshot'], percent_of($base, $b['commission_rate_snapshot']));
        }

        // 2. Bookings billed on an issued/paid statement that changed since: bill or credit the difference.
        $credits = agreed_credits($pid, $cur);
        $plans = [];
        foreach (rows('SELECT b.*, ' . BOOKING_REFUNDED_SQL . " AS refunded_sum, x.billed_src, x.billed_base, x.billed_amount, x.currencies, x.billed_currency, x.billed_fx, x.billed_rate, x.billed_on
            FROM bookings b JOIN (SELECT l.booking_id, SUM(l.src_base) AS billed_src, SUM(l.base) AS billed_base, SUM(l.amount) AS billed_amount, COUNT(DISTINCT s.currency) AS currencies,
                    MAX(s.currency) AS billed_currency, MAX(CASE WHEN l.kind = 'booking' THEN l.fx_rate END) AS billed_fx, MAX(CASE WHEN l.kind = 'booking' THEN l.rate END) AS billed_rate,
                    MAX(CASE WHEN l.kind = 'booking' THEN s.id END) AS billed_on
                FROM statement_lines l JOIN statements s ON s.id = l.statement_id AND s.property_id = l.property_id
                WHERE l.property_id = ? AND l.booking_id IS NOT NULL AND l.kind <> 'dispute' AND s.status <> 'void' AND s.id <> ?
                GROUP BY l.booking_id HAVING SUM(l.kind = 'booking' AND s.status IN ('issued', 'paid')) > 0) x ON x.booking_id = b.id
            WHERE b.property_id = ? ORDER BY b.id", [$pid, $sid, $pid]) as $b) {
            $on = (int)$b['billed_on'];
            $plans[$on] ??= json_decode((string)val('SELECT plan_snapshot FROM statements WHERE id = ? AND property_id = ?', [$on, $pid]), true) ?: [];
            if ($b['status'] === 'cancelled') $want = 0;
            elseif (in_array($b['status'], BILLABLE_STATUSES, true)) $want = commission_base_cents($b, $plans[$on]);
            else continue;
            $diff = $want - to_cents($b['billed_src']);
            if ($diff === 0) continue;
            if ((int)$b['currencies'] === 1 && $b['billed_currency'] === $cur) {
                $fx = $b['billed_fx'];                                   // same rate as when it was billed, so it nets to the cent
                $base = fx_cents($want, $fx) - to_cents($b['billed_base']);
                // A credit agreed in a dispute (section 3) is kept: the booking ends at its new commission less that credit, never below zero.
                $credit = $credits[(int)$b['id']] ?? 0;
                $amount = max(0, percent_of(fx_cents($want, $fx), $b['billed_rate']) - $credit) - (to_cents($b['billed_amount']) - $credit);
            } else {
                $fx = statement_fx($b['currency'], $cur);
                $base = fx_cents($diff, $fx);
                $amount = percent_of($base, $b['billed_rate']);
            }
            $gone = $b['status'] === 'cancelled';
            $line($gone ? 'cancellation' : 'correction', $b, ($gone ? 'Cancelled after billing: ' : 'Changed after billing: ') . $b['guest_name'], $base, $diff, $fx, $b['billed_rate'], $amount);
        }

        // 3. Credits agreed in disputes that are not on another statement yet.
        foreach (rows("SELECT d.*, l.reference, o.number FROM commission_disputes d JOIN statements o ON o.id = d.statement_id AND o.property_id = d.property_id
                JOIN statement_lines l ON l.id = d.statement_line_id AND l.property_id = d.property_id
            WHERE d.property_id = ? AND d.status = 'accepted' AND o.status <> 'void'
                AND NOT EXISTS (SELECT 1 FROM statement_lines x JOIN statements s ON s.id = x.statement_id AND s.property_id = x.property_id WHERE x.property_id = d.property_id AND x.dispute_id = d.id AND s.status <> 'void' AND s.id <> ?)
            ORDER BY d.id", [$pid, $sid]) as $d) {
            $fx = statement_fx($d['currency'], $cur);
            insert('statement_lines', ['property_id' => $pid, 'statement_id' => $sid, 'kind' => 'dispute', 'booking_id' => $d['booking_id'], 'dispute_id' => $d['id'], 'reference' => $d['reference'],
                'description' => 'Credit for statement ' . $d['number'], 'fx_rate' => $fx, 'amount' => from_cents(-fx_cents(to_cents($d['credit_amount']), $fx)), 'created_at' => now()]);
        }
        $st = recalc_statement(row('SELECT * FROM statements WHERE id = ?', [$sid]));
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
    $fee = in_array($plan['billing_type'] ?? '', ['monthly', 'hybrid'], true) ? fx_cents(to_cents($plan['monthly_fee_lkr'] ?? '0'), $st['fee_fx_rate']) : 0;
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
    email_statement($st, $p, 'statement_issued', 'Your ' . BRAND . ' statement ' . $st['number'], statement_email_html($st, $p));
    return $st;
}

// The property's owners, or its contact address when it has none.
function statement_recipients(array $p): array
{
    $owners = array_column(rows("SELECT u.email FROM property_users pu JOIN users u ON u.id = pu.user_id WHERE pu.property_id = ? AND pu.role = 'owner'", [$p['id']]), 'email');
    if (!$owners && ($c = property_contact_email($p))) $owners = [$c];
    return array_values(array_unique($owners));
}

function email_statement(array $st, array $p, string $template, string $subject, string $html): void
{
    foreach (statement_recipients($p) as $to) {
        $id = insert('email_log', ['property_id' => $p['id'], 'to_email' => $to, 'template' => $template, 'subject' => $subject,
            'html' => $html, 'from_name' => BRAND, 'attach_voucher' => 0, 'attach_statement_id' => $st['id'], 'status' => 'queued', 'attempts' => 0,
            'next_attempt_at' => now(), 'created_at' => now()]);
        send_queued_email($id);
    }
}

function statement_email_html(array $st, array $p): string
{
    return '<div style="font-family:Arial,sans-serif;color:#10261a;max-width:560px;margin:auto"><div style="background:#0E4A2F;color:#fff;padding:18px 22px;border-radius:18px 18px 0 0;font-weight:800">' . BRAND . '</div>'
        . '<div style="background:#fff;padding:22px;border:1px solid #e3eadf;border-top:0;border-radius:0 0 18px 18px"><h1 style="font-size:19px;margin:0 0 8px">Statement ' . h($st['number']) . '</h1>'
        . '<p>Hello ' . h($p['name']) . ', your statement for ' . h(date('F Y', strtotime($st['period_month'] . '-01'))) . ' is attached.</p>'
        . '<p style="font-size:18px"><b>Total due: ' . h(money($st['total_due'], $st['currency'])) . '</b><br><span style="color:#5b6b60">Please pay by ' . h(nice_date($st['due_at'])) . ' by bank transfer to The Difference Digital, quoting ' . h($st['number']) . '.</span></p>'
        . '<p><a href="' . h(app_url('/dashboard/billing/' . $st['id'])) . '" style="background:#D4F26A;color:#10261a;padding:11px 20px;border-radius:999px;text-decoration:none;font-weight:800">View statement</a></p></div></div>';
}

function mark_statement_paid(array $st, string $reference): array
{
    if ($st['status'] !== 'issued') return $st;
    $left = statement_balance($st)['left'];
    if ($left > 0) return record_statement_payment($st, from_cents($left), $reference, date('Y-m-d'), current_user()['id'] ?? null)[0];
    return close_paid_statement($st, $reference);
}

/** In cents: paid so far, left to pay, amount of lines in an open dispute, and what is due now (left without the disputed part). */
function statement_balance(array $st): array
{
    $a = [$st['property_id'], $st['id']];
    $paid = to_cents(val('SELECT COALESCE(SUM(amount), 0) FROM statement_payments WHERE property_id = ? AND statement_id = ?', $a));
    $left = $st['status'] === 'issued' ? max(0, to_cents($st['total_due']) - $paid) : 0;
    $disputed = to_cents(val("SELECT COALESCE(SUM(line_amount), 0) FROM commission_disputes WHERE property_id = ? AND statement_id = ? AND status = 'open'", $a));
    return ['paid' => $paid, 'left' => $left, 'disputed' => $disputed, 'due_now' => max(0, $left - $disputed)];
}

function statement_payments(array $st): array
{
    return rows('SELECT * FROM statement_payments WHERE property_id = ? AND statement_id = ? ORDER BY paid_on, id', [$st['property_id'], $st['id']]);
}

/** Writes down money a property sent for a statement, all or part of it. Returns [statement, error or null]. */
function record_statement_payment(array $st, string $amount, string $reference, string $paidOn, ?int $userId): array
{
    $reference = mb_substr(trim($reference), 0, 100);
    if ($reference === '') return [$st, 'Enter the bank transfer reference.'];
    if (!valid_date($paidOn) || $paidOn > date('Y-m-d')) return [$st, 'Enter the date the money arrived.'];
    $cents = to_cents($amount);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = row('SELECT * FROM statements WHERE id = ? AND property_id = ? FOR UPDATE', [$st['id'], $st['property_id']]);
        $left = statement_balance($st)['left'];
        $err = $st['status'] !== 'issued' ? 'Only an issued statement can be paid.'
            : ($cents <= 0 ? 'Enter the amount received.' : ($cents > $left ? 'Only ' . money(from_cents($left), $st['currency']) . ' is left to pay on this statement.' : null));
        if ($err) { $pdo->rollBack(); return [$st, $err]; }
        insert('statement_payments', ['property_id' => $st['property_id'], 'statement_id' => $st['id'], 'amount' => from_cents($cents), 'reference' => $reference, 'paid_on' => $paidOn, 'recorded_by' => $userId, 'created_at' => now()]);
        log_activity('statement.payment_recorded', ['property_id' => (int)$st['property_id'], 'user_id' => $userId, 'entity_type' => 'statement', 'entity_id' => (int)$st['id'], 'meta' => ['number' => $st['number'], 'amount' => from_cents($cents)]]);
        if ($cents === $left) $st = close_paid_statement($st, $reference);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return [$st, null];
}

function close_paid_statement(array $st, string $reference): array
{
    update_where('statements', ['status' => 'paid', 'paid_at' => now(), 'payment_reference' => mb_substr($reference, 0, 100), 'updated_at' => now()], 'id = ? AND property_id = ?', [$st['id'], $st['property_id']]);
    log_activity('statement.paid', ['property_id' => (int)$st['property_id'], 'entity_type' => 'statement', 'entity_id' => (int)$st['id'], 'meta' => ['number' => $st['number'], 'reference' => $reference]]);
    return row('SELECT * FROM statements WHERE id = ?', [$st['id']]);
}

function void_statement(array $st, string $reason): array
{
    if (!in_array($st['status'], ['draft', 'issued'], true)) return $st;
    if (statement_balance($st)['paid'] > 0) throw new RuntimeException('Money was already received for this statement, so it can\'t be voided. Use a credit on the next one.');
    foreach (rows("SELECT * FROM commission_disputes WHERE property_id = ? AND statement_id = ? AND status = 'open'", [$st['property_id'], $st['id']]) as $d) withdraw_dispute($d);
    update_where('statements', ['status' => 'void', 'void_seq' => $st['id'], 'notes' => trim(($st['notes'] ?? '') . "\nVoid: " . $reason), 'updated_at' => now()], 'id = ? AND property_id = ?', [$st['id'], $st['property_id']]);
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
// One whose whole unpaid amount is being disputed doesn't count until the dispute has an answer.
function property_overdue_statements(int $pid): array
{
    return array_values(array_filter(rows("SELECT * FROM statements WHERE property_id = ? AND status = 'issued' AND due_at < ?", [$pid, date('Y-m-d H:i:s', time() - 30 * 86400)]),
        fn($st) => statement_balance($st)['due_now'] > 0));
}

const REMINDER_DAYS = [1, 7, 21]; // days after the due date

/**
 * Nightly, safe to repeat: emails owners about unpaid statements, at most three times each and only where the feature is on.
 * A server that was off for a while sends one reminder, not all the missed ones. Returns how many statements were chased.
 */
function send_statement_reminders(): int
{
    $n = 0;
    foreach (rows("SELECT * FROM statements WHERE status = 'issued' AND due_at < ? AND reminders_sent < ? ORDER BY id", [now(), count(REMINDER_DAYS)]) as $st) {
        $late = (time() - strtotime($st['due_at'])) / 86400;
        $step = count(array_filter(REMINDER_DAYS, fn($d) => $late >= $d));
        if ($step <= (int)$st['reminders_sent'] || !feature_on('statement_reminders', (int)$st['property_id'])) continue;
        $due = statement_balance($st)['due_now'];
        if ($due <= 0) continue;
        if (q("UPDATE statements SET reminders_sent = ? WHERE id = ? AND property_id = ? AND reminders_sent = ? AND status = 'issued'", [$step, $st['id'], $st['property_id'], $st['reminders_sent']])->rowCount() !== 1) continue;
        $p = row('SELECT * FROM properties WHERE id = ?', [$st['property_id']]);
        $html = mail_layout('Statement ' . $st['number'] . ' is overdue', '<p>Hello ' . h($p['name']) . ',</p><p><b>' . h(money(from_cents($due), $st['currency'])) . '</b> was due on ' . h(nice_date($st['due_at']))
            . '. Please pay by bank transfer to The Difference Digital, quoting ' . h($st['number']) . '. If you have just paid, thank you, and please ignore this email.</p>', 'View statement', app_url('/dashboard/billing/' . $st['id']));
        email_statement($st, $p, 'statement_reminder', 'Reminder: statement ' . $st['number'] . ' is overdue', $html);
        log_activity('statement.reminder_sent', ['property_id' => (int)$p['id'], 'user_id' => null, 'entity_type' => 'statement', 'entity_id' => (int)$st['id'], 'meta' => ['number' => $st['number'], 'amount' => from_cents($due)]]);
        $n++;
    }
    return $n;
}

function booking_page_suspended(array $p): bool
{
    return platform_setting('suspend_overdue_booking_pages', '0') === '1' && property_overdue_statements((int)$p['id']);
}

function statement_lines(array $st): array
{
    return rows('SELECT * FROM statement_lines WHERE property_id = ? AND statement_id = ? ORDER BY FIELD(kind, \'booking\', \'cancellation\', \'correction\', \'dispute\', \'manual\'), id', [$st['property_id'], $st['id']]);
}

function statement_pdf(array $st, array $p): string
{
    $cur = $st['currency'];
    $lines = statement_lines($st);
    $book = array_map(fn($l) => [$l['reference'], $l['description'], money($l['base'], $cur), pct($l['rate']), money($l['amount'], $cur)], array_filter($lines, fn($l) => $l['kind'] === 'booking'));
    $adj = array_map(fn($l) => [STATEMENT_LINE_KINDS[$l['kind']], ($l['reference'] ? $l['reference'] . ' · ' : '') . $l['description'], money($l['amount'], $cur)], array_filter($lines, fn($l) => $l['kind'] !== 'booking'));
    $summary = [['Monthly fee', money($st['monthly_fee'], $cur)], ['Commission (' . count($book) . ' bookings, base ' . money($st['commission_base'], $cur) . ')', money($st['commission_amount'], $cur)],
        ['Adjustments', money($st['adjustments'], $cur)], ['TOTAL DUE', money($st['total_due'], $cur)]];
    $plan = json_decode((string)$st['plan_snapshot'], true) ?: [];
    return table_pdf('Statement ' . ($st['number'] ?: '(draft)'), BRAND . ' by The Difference Digital · ' . $p['name'] . ' · ' . date('F Y', strtotime($st['period_month'] . '-01'))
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
    foreach (rows('SELECT * FROM properties WHERE plan_id IS NOT NULL AND is_demo = 0 ORDER BY id') as $p) {
        // One property's problem must not stop the others.
        try { if (generate_statement($p, $month)) $n++; }
        catch (Throwable $e) {
            error_log('[tdd-booking] statement ' . $p['id'] . ' ' . $month . ': ' . $e->getMessage());
            log_activity('statement.failed', ['property_id' => (int)$p['id'], 'user_id' => null, 'meta' => ['period' => $month, 'error' => mb_substr($e->getMessage(), 0, 200)]]);
        }
    }
    return $n;
}
