<?php
declare(strict_types=1);

// Payment checks: compares what each booking says was paid with its payment rows, and lists money that needs a person.
// Nothing here moves money. The property refunds from its own gateway account and then records the refund.
const RECON_KINDS = [
    'unconfirmed' => ['Paid but not confirmed', 'The guest has paid, but the booking is not confirmed. Open it and confirm it, or refund the guest.'],
    'amount' => ['Paid amount doesn\'t match', 'The amount on the booking is different from its recorded payments. Check it against your gateway account.'],
    'rejected' => ['Wrong amount received', 'This payment doesn\'t count as paid because the amount was wrong. Refund it from your gateway account, then record the refund.'],
    'chargeback' => ['Chargeback', 'The bank took this money back. Contact the guest, then mark it as dealt with.'],
    'cancelled_paid' => ['Cancelled, money kept', 'The booking is cancelled but still has money recorded. Record the refund you made, or mark it as dealt with if your policy lets you keep it.'],
];

/** Everything wrong right now: [item_key => [kind, booking_id, payment_id, amount, currency, detail]]. */
function recon_find(int $pid): array
{
    $out = [];
    foreach (rows("SELECT pay.* FROM payments pay JOIN bookings b ON b.id = pay.booking_id AND b.property_id = pay.property_id
        WHERE pay.property_id = ? AND ((pay.applied = 0 AND pay.updated_at < ?)
            OR (pay.applied = 1 AND pay.status = 'success' AND pay.provider <> 'manual' AND b.status IN ('pending', 'expired', 'payment_conflict')))", [$pid, date('Y-m-d H:i:s', time() - 900)]) as $x) {
        $out["unconfirmed:{$x['id']}"] = ['unconfirmed', (int)$x['booking_id'], (int)$x['id'], $x['amount'], $x['currency'], 'Paid ' . money($x['amount'], $x['currency']) . ' on ' . nice_date($x['created_at'])];
    }
    // Bookings made from an OTA block were paid to the OTA, so they have no payment rows here.
    foreach (rows("SELECT b.id, b.currency, b.amount_paid,
            COALESCE(SUM(CASE WHEN pay.status = 'success' THEN pay.amount WHEN pay.status = 'refunded' AND o.status = 'success' THEN -pay.amount ELSE 0 END), 0) AS counted
        FROM bookings b LEFT JOIN payments pay ON pay.property_id = b.property_id AND pay.booking_id = b.id
            LEFT JOIN payments o ON o.property_id = pay.property_id AND o.id = pay.refund_of_id
        WHERE b.property_id = ? AND b.source <> 'ota' GROUP BY b.id, b.currency, b.amount_paid HAVING b.amount_paid <> counted", [$pid]) as $x) {
        $diff = from_cents(to_cents($x['amount_paid']) - to_cents($x['counted']));
        $out["amount:{$x['id']}"] = ['amount', (int)$x['id'], null, $diff, $x['currency'], 'Booking says ' . money($x['amount_paid'], $x['currency']) . ', payments add up to ' . money($x['counted'], $x['currency'])];
    }
    foreach (rows("SELECT pay.*, (SELECT COALESCE(SUM(r.amount), 0) FROM payments r WHERE r.property_id = pay.property_id AND r.refund_of_id = pay.id AND r.status = 'refunded') AS refunded
        FROM payments pay WHERE pay.property_id = ? AND pay.status IN ('rejected', 'chargedback')", [$pid]) as $x) {
        $left = from_cents(to_cents($x['amount']) - to_cents($x['refunded']));
        if (to_cents($left) <= 0) continue;
        $kind = $x['status'] === 'rejected' ? 'rejected' : 'chargeback';
        $out["$kind:{$x['id']}"] = [$kind, (int)$x['booking_id'], (int)$x['id'], $left, $x['currency'], (PAYMENT_GATEWAYS[$x['provider']]['name'] ?? ucfirst($x['provider'])) . ', ' . nice_date($x['created_at'])];
    }
    foreach (rows("SELECT id, amount_paid, currency, cancelled_at FROM bookings WHERE property_id = ? AND status = 'cancelled' AND source <> 'ota' AND amount_paid > 0", [$pid]) as $x) {
        $out["cancelled:{$x['id']}"] = ['cancelled_paid', (int)$x['id'], null, $x['amount_paid'], $x['currency'], 'Cancelled ' . nice_date($x['cancelled_at'])];
    }
    return $out;
}

/**
 * Saves what recon_find() sees. Safe to repeat: a problem that is gone closes by itself, and one that a person
 * closed stays closed unless its amount changes. Returns the number open.
 */
function reconcile_property(int $pid): int
{
    $found = recon_find($pid);
    $have = array_column(rows('SELECT * FROM reconciliation_items WHERE property_id = ?', [$pid]), null, 'item_key');
    foreach ($found as $key => [$kind, $bid, $payId, $amount, $cur, $detail]) {
        $old = $have[$key] ?? null;
        if (!$old) {
            q('INSERT IGNORE INTO reconciliation_items (property_id, booking_id, payment_id, kind, item_key, amount, currency, detail, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$pid, $bid, $payId, $kind, $key, $amount, $cur, $detail, now(), now()]);
            continue;
        }
        if ($old['status'] === 'resolved' && $old['resolved_by'] !== null && to_cents($old['amount']) === to_cents($amount)) continue;
        update_where('reconciliation_items', ['status' => 'open', 'amount' => $amount, 'detail' => $detail, 'note' => null, 'resolved_by' => null, 'resolved_at' => null, 'updated_at' => now()],
            'id = ? AND property_id = ?', [$old['id'], $pid]);
    }
    foreach (array_diff_key($have, $found) as $old) {
        if ($old['status'] === 'open') update_where('reconciliation_items', ['status' => 'resolved', 'note' => 'Put right', 'resolved_at' => now(), 'updated_at' => now()], 'id = ? AND property_id = ?', [$old['id'], $pid]);
    }
    return (int)val("SELECT COUNT(*) FROM reconciliation_items WHERE property_id = ? AND status = 'open'", [$pid]);
}

// Nightly. One property's problem must not stop the others, but the job still reports it.
function reconcile_all(): int
{
    $n = 0;
    $failed = [];
    foreach (rows('SELECT id FROM properties WHERE is_demo = 0 ORDER BY id') as $p) {
        try { $n += reconcile_property((int)$p['id']); } catch (Throwable $e) {
            error_log("[tdd-booking] payment checks {$p['id']}: " . $e->getMessage());
            $failed[] = $p['id'];
        }
    }
    if ($failed) throw new RuntimeException('Payment checks failed for properties ' . implode(', ', $failed));
    return $n;
}

// A person says this one is dealt with. Returns an error or null.
function resolve_recon_item(int $pid, int $id, string $note, int $userId): ?string
{
    $note = mb_substr(trim($note), 0, 255);
    if (mb_strlen($note) < 3) return 'Write a short note saying what you did.';
    $x = row("SELECT r.*, b.reference FROM reconciliation_items r JOIN bookings b ON b.id = r.booking_id AND b.property_id = r.property_id WHERE r.id = ? AND r.property_id = ? AND r.status = 'open'", [$id, $pid]);
    if (!$x) return 'That check is already closed.';
    update_where('reconciliation_items', ['status' => 'resolved', 'note' => $note, 'resolved_by' => $userId, 'resolved_at' => now(), 'updated_at' => now()], 'id = ? AND property_id = ?', [$id, $pid]);
    log_activity('payment_check.resolved', ['property_id' => $pid, 'entity_type' => 'booking', 'entity_id' => (int)$x['booking_id'],
        'meta' => ['reference' => $x['reference'], 'section' => RECON_KINDS[$x['kind']][0] ?? $x['kind'], 'amount' => $x['amount'], 'reason' => $note]]);
    return null;
}

// The open list, shared by the owner and admin screens. $bookingLink: item => address or ''.
function recon_list_html(array $items, string $action, callable $bookingLink): string
{
    $out = '';
    foreach (RECON_KINDS as $kind => [$name, $help]) {
        $mine = array_filter($items, fn($x) => $x['kind'] === $kind);
        if (!$mine) continue;
        $out .= '<section class="card"><div class="card-head"><h2>' . h($name) . '</h2>' . badge((string)count($mine), 'warn') . '</div><p class="muted small">' . h($help) . '</p>'
            . '<div class="table-wrap"><table class="table"><thead><tr><th>Booking</th><th>Details</th><th class="num">Amount</th><th></th></tr></thead><tbody>';
        foreach ($mine as $x) {
            $ref = '<b>' . h($x['reference']) . '</b>';
            $link = $bookingLink($x);
            $out .= '<tr><td>' . ($link ? '<a href="' . h($link) . '">' . $ref . '</a>' : $ref) . (isset($x['property_name']) ? '<br><small class="muted">' . h($x['property_name']) . '</small>' : '')
                . '</td><td class="small">' . h($x['detail']) . '</td><td class="num nowrap">' . h(money($x['amount'], $x['currency'])) . '</td>'
                . '<td><form method="post" action="' . h($action) . '" class="inline-form wrap">' . csrf_field() . '<input type="hidden" name="do" value="resolve"><input type="hidden" name="id" value="' . (int)$x['id'] . '">'
                . '<input name="note" placeholder="What did you do?" aria-label="What did you do about ' . h($x['reference']) . '?" maxlength="255" required><button class="btn sm" type="submit">Dealt with</button></form></td></tr>';
        }
        $out .= '</tbody></table></div></section>';
    }
    return $out;
}
