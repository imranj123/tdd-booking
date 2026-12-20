<?php
declare(strict_types=1);

// An owner questions one line of an issued statement. The statement never changes: an agreed credit
// becomes a 'dispute' line on the next one (generate_statement). While a dispute is open, that line's amount is not chased.
const DISPUTE_STATUSES = ['open' => 'Open', 'accepted' => 'Credit agreed', 'rejected' => 'Not changed', 'withdrawn' => 'Closed'];
const DISPUTE_REASONS = ['cancelled' => 'The booking was cancelled', 'no_stay' => 'The guest did not stay or pay', 'amount' => 'The amount is wrong',
    'not_direct' => 'This was not a direct booking', 'duplicate' => 'It was charged twice', 'other' => 'Something else'];

function dispute_badge(array $d): string
{
    return badge(DISPUTE_STATUSES[$d['status']], ['open' => 'warn', 'accepted' => 'ok'][$d['status']] ?? '');
}

function line_can_be_disputed(array $st, array $line): bool
{
    return in_array($st['status'], ['issued', 'paid'], true) && $line['kind'] !== 'dispute' && to_cents($line['amount']) > 0;
}

function dispute_text_error(string $body): ?string
{
    $n = mb_strlen(trim($body));
    return $n < 5 ? 'Write a few words to explain.' : ($n > 2000 ? 'Keep it under 2,000 characters.' : null);
}

function insert_dispute_message(array $d, string $body, ?int $userId, bool $admin): void
{
    insert('dispute_messages', ['property_id' => $d['property_id'], 'dispute_id' => $d['id'], 'user_id' => $userId, 'from_admin' => $admin ? 1 : 0, 'body' => trim($body), 'created_at' => now()]);
}

/** Returns [dispute or null, error or null]. */
function open_dispute(array $st, array $line, string $reason, string $body, int $userId): array
{
    if ((int)$line['statement_id'] !== (int)$st['id'] || (int)$line['property_id'] !== (int)$st['property_id'] || !line_can_be_disputed($st, $line)) return [null, 'This line can\'t be disputed.'];
    if (!isset(DISPUTE_REASONS[$reason])) return [null, 'Choose a reason.'];
    if ($e = dispute_text_error($body)) return [null, $e];
    $pid = (int)$st['property_id'];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $id = insert('commission_disputes', ['property_id' => $pid, 'statement_id' => $st['id'], 'statement_line_id' => $line['id'], 'booking_id' => $line['booking_id'], 'reason' => $reason,
            'line_amount' => $line['amount'], 'currency' => $st['currency'], 'opened_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        $d = row('SELECT * FROM commission_disputes WHERE id = ? AND property_id = ?', [$id, $pid]);
        insert_dispute_message($d, $body, $userId, false);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof PDOException && $e->getCode() === '23000') return [null, 'This line already has a dispute.'];
        throw $e;
    }
    log_activity('dispute.opened', ['property_id' => $pid, 'entity_type' => 'statement', 'entity_id' => (int)$st['id'],
        'meta' => ['number' => $st['number'], 'reference' => $line['reference'], 'amount' => $line['amount'], 'reason' => DISPUTE_REASONS[$reason]]]);
    notify_dispute($d, true, 'New billing dispute');
    return [$d, null];
}

// The messages stay in the dashboard; the email only says there is something to read.
function notify_dispute(array $d, bool $toAdmin, string $title): void
{
    $p = row('SELECT * FROM properties WHERE id = ?', [$d['property_id']]);
    $number = (string)val('SELECT number FROM statements WHERE id = ? AND property_id = ?', [$d['statement_id'], $d['property_id']]);
    $to = $toAdmin ? array_column(rows('SELECT email FROM users WHERE is_super_admin = 1'), 'email') : statement_recipients($p);
    $url = app_url($toAdmin ? '/admin/disputes/' . $d['id'] : '/dashboard/billing/' . $d['statement_id'] . '/lines/' . $d['statement_line_id']);
    $html = mail_layout($title, '<p>' . h($p['name']) . ', statement ' . h($number) . ', charge of ' . h(money($d['line_amount'], $d['currency'])) . '.</p>', 'Read and reply', $url);
    foreach ($to as $email) queue_email($p, null, $email, 'dispute', $title . ' — ' . $number, $html, ['from_name' => BRAND]);
}

function add_dispute_message(array $d, string $body, int $userId, bool $admin): ?string
{
    if ($e = dispute_text_error($body)) return $e;
    if (val('SELECT status FROM commission_disputes WHERE id = ? AND property_id = ?', [$d['id'], $d['property_id']]) !== 'open') return 'This dispute is closed.';
    insert_dispute_message($d, $body, $userId, $admin);
    notify_dispute($d, !$admin, 'New reply to a billing dispute');
    return null;
}

// Credits agreed per booking, in cents. A credit for a statement that was voided no longer counts.
function agreed_credits(int $pid, string $currency): array
{
    $out = [];
    foreach (rows("SELECT d.booking_id, SUM(d.credit_amount) AS v FROM commission_disputes d JOIN statements s ON s.id = d.statement_id AND s.property_id = d.property_id
        WHERE d.property_id = ? AND d.status = 'accepted' AND d.currency = ? AND d.booking_id IS NOT NULL AND s.status <> 'void' GROUP BY d.booking_id", [$pid, $currency]) as $r) $out[(int)$r['booking_id']] = to_cents($r['v']);
    return $out;
}

// The most that can be credited, in cents: never more than the line, nor than what is left of everything billed for that booking.
function dispute_max_credit(array $d): int
{
    $max = to_cents($d['line_amount']);
    if (!$d['booking_id']) return $max;
    $billed = to_cents(val("SELECT COALESCE(SUM(l.amount), 0) FROM statement_lines l JOIN statements s ON s.id = l.statement_id AND s.property_id = l.property_id
        WHERE l.property_id = ? AND l.booking_id = ? AND l.kind <> 'dispute' AND s.status IN ('issued', 'paid') AND s.currency = ?", [$d['property_id'], $d['booking_id'], $d['currency']]));
    return max(0, min($max, $billed - (agreed_credits((int)$d['property_id'], $d['currency'])[(int)$d['booking_id']] ?? 0)));
}

/** Super admin's answer: 'accepted' with a credit, or 'rejected'. Returns an error or null. */
function decide_dispute(array $d, string $status, string $credit, string $body, int $userId): ?string
{
    if (!in_array($status, ['accepted', 'rejected'], true)) return 'Choose an answer.';
    if ($e = dispute_text_error($body)) return $e;
    if ($status === 'accepted' && !preg_match('/^\d{1,10}(\.\d{1,2})?$/', $credit)) return 'Enter the credit, e.g. 1500.00';
    $cents = $status === 'accepted' ? to_cents($credit) : 0;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // The property row is locked so two answers about the same booking can't both use up its amount.
        row('SELECT id FROM properties WHERE id = ? FOR UPDATE', [$d['property_id']]);
        $d = row('SELECT * FROM commission_disputes WHERE id = ? AND property_id = ? FOR UPDATE', [$d['id'], $d['property_id']]);
        $max = dispute_max_credit($d);
        $err = $d['status'] !== 'open' ? 'This dispute is already closed.'
            : ($status === 'accepted' && ($cents <= 0 || $cents > $max) ? 'The credit can be up to ' . money(from_cents($max), $d['currency']) . '.' : null);
        if ($err) { $pdo->rollBack(); return $err; }
        update_where('commission_disputes', ['status' => $status, 'credit_amount' => $status === 'accepted' ? from_cents($cents) : null, 'decided_by' => $userId, 'decided_at' => now(), 'updated_at' => now()],
            'id = ? AND property_id = ?', [$d['id'], $d['property_id']]);
        insert_dispute_message($d, $body, $userId, true);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $number = val('SELECT number FROM statements WHERE id = ? AND property_id = ?', [$d['statement_id'], $d['property_id']]);
    log_activity('dispute.' . $status, ['property_id' => (int)$d['property_id'], 'entity_type' => 'statement', 'entity_id' => (int)$d['statement_id'],
        'meta' => ['number' => $number] + ($status === 'accepted' ? ['amount' => from_cents($cents)] : [])]);
    notify_dispute($d, false, 'Your billing dispute has an answer');
    return null;
}

function withdraw_dispute(array $d): bool
{
    $ok = q("UPDATE commission_disputes SET status = 'withdrawn', decided_at = ?, updated_at = ? WHERE id = ? AND property_id = ? AND status = 'open'", [now(), now(), $d['id'], $d['property_id']])->rowCount() === 1;
    if ($ok) log_activity('dispute.withdrawn', ['property_id' => (int)$d['property_id'], 'entity_type' => 'statement', 'entity_id' => (int)$d['statement_id']]);
    return $ok;
}

// The statement that carries an agreed credit, or null while it waits for the next one.
function dispute_credit_statement(array $d): ?array
{
    return row("SELECT s.* FROM statement_lines l JOIN statements s ON s.id = l.statement_id AND s.property_id = l.property_id
        WHERE l.property_id = ? AND l.dispute_id = ? AND s.status <> 'void' ORDER BY s.id DESC LIMIT 1", [$d['property_id'], $d['id']]);
}

// Messages and the outcome, the same on both sides.
function dispute_thread_html(array $d, bool $admin): string
{
    $out = '<ul class="feed">';
    foreach (rows('SELECT m.*, u.name AS user_name FROM dispute_messages m LEFT JOIN users u ON u.id = m.user_id WHERE m.property_id = ? AND m.dispute_id = ? ORDER BY m.id', [$d['property_id'], $d['id']]) as $m) {
        $who = $m['from_admin'] ? BRAND . ' billing' : ($m['user_name'] ?? 'Property');
        $out .= '<li><b>' . h($who) . '</b> <span class="muted small">' . h(nice_datetime($m['created_at'])) . '</span><br>' . nl2br(h($m['body'])) . '</li>';
    }
    $out .= '</ul>';
    if ($d['status'] === 'accepted') {
        $s = dispute_credit_statement($d);
        $out .= '<div class="flash ok">Credit agreed: <b>' . h(money($d['credit_amount'], $d['currency'])) . '</b>. '
            . ($s && ($admin || $s['status'] !== 'draft') ? 'It is on statement ' . h($s['number'] ?: 'draft #' . $s['id']) . '.' : 'It will be taken off the next statement.') . '</div>';
    } elseif ($d['status'] === 'rejected') $out .= '<div class="flash info">The charge was checked and stays as it is.</div>';
    elseif ($d['status'] === 'withdrawn') $out .= '<div class="flash info">This dispute was closed without a change.</div>';
    return $out;
}
