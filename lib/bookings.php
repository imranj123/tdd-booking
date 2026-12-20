<?php
declare(strict_types=1);

// Booking life cycle: confirm, wait for approval, cancel, stay status, payments, payment notifications.
// Every function takes a booking row (which carries property_id) and filters by property_id.

const BOOKING_STATUS_LABELS = ['pending' => 'Pending', 'confirmed' => 'Confirmed', 'cancelled' => 'Cancelled', 'checked_in' => 'Checked in',
    'checked_out' => 'Checked out', 'no_show' => 'No-show', 'expired' => 'Expired', 'payment_conflict' => 'Payment conflict'];
const PAYMENT_STATUS_LABELS = ['unpaid' => 'Unpaid', 'deposit_paid' => 'Deposit paid', 'paid' => 'Paid', 'refunded' => 'Refunded'];
const MANUAL_PAYMENT_METHODS = ['cash' => 'Cash', 'card' => 'Card', 'bank_transfer' => 'Bank transfer'];
const BOOKING_SOURCES = ['website' => 'Website', 'manual' => 'Manual', 'ota' => 'OTA'];

// "OTA · Airbnb" for bookings made from an OTA block, else the plain source name.
function booking_source_label(array $b): string
{
    $l = BOOKING_SOURCES[$b['source']] ?? (string)$b['source'];
    return $b['source'] === 'ota' && !empty($b['ota_channel']) ? $l . ' · ' . ical_channel_label($b['ota_channel']) : $l;
}

function booking_status_label(array $b): string
{
    if ($b['status'] === 'pending' && !empty($b['awaiting_approval'])) return t('Awaiting approval');
    return t(BOOKING_STATUS_LABELS[$b['status']] ?? ucfirst((string)$b['status']));
}

function booking_status_badge(array $b): string
{
    $k = ['confirmed' => 'ok', 'checked_in' => 'ok', 'checked_out' => '', 'pending' => 'warn', 'cancelled' => 'err', 'no_show' => 'err', 'expired' => '', 'payment_conflict' => 'err'][$b['status']] ?? '';
    return badge(booking_status_label($b), $k);
}

function reload_booking(array $b): array { return row('SELECT * FROM bookings WHERE id = ? AND property_id = ?', [$b['id'], $b['property_id']]); }
function booking_property(array $b): array { return row('SELECT * FROM properties WHERE id = ?', [$b['property_id']]); }

function payment_status_for(string $paid, string $depositDue, string $total): string
{
    $p = to_cents($paid);
    if ($p <= 0) return 'unpaid';
    return $p >= to_cents($total) ? 'paid' : 'deposit_paid';
}

/**
 * Inside a transaction: makes the booking's unit-nights 'booked' (or a non-expiring hold for approval).
 * Re-checks that every unit is still free (its own rows don't count). Returns false if any unit was taken.
 */
function secure_booking_nights(array $b, string $reason = 'booked'): bool
{
    $pid = (int)$b['property_id'];
    q('SELECT id FROM properties WHERE id = ? FOR UPDATE', [$pid]);
    q('DELETE FROM availability_blocks WHERE property_id = ? AND booking_id = ?', [$pid, $b['id']]);
    $free = free_units_by_type($pid, $b['check_in'], $b['check_out']);
    $rooms = rows('SELECT * FROM booking_rooms WHERE property_id = ? AND booking_id = ?', [$pid, $b['id']]);
    foreach ($rooms as $r) {
        $ids = array_map(fn($u) => (int)$u['id'], $free[(int)$r['room_type_id']] ?? []);
        if (!$r['unit_id'] || !in_array((int)$r['unit_id'], $ids, true)) return false;
    }
    $ins = db()->prepare('INSERT INTO availability_blocks (property_id, unit_id, date, reason, booking_id, hold_expires_at, created_at) VALUES (?, ?, ?, ?, ?, NULL, ?)');
    try {
        foreach ($rooms as $r) foreach (date_range($b['check_in'], $b['check_out']) as $d) $ins->execute([$pid, $r['unit_id'], $d, $reason, $b['id'], now()]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') return false;
        throw $e;
    }
    return true;
}

/**
 * Confirms a booking (payment received, owner approval or auto-confirm). $o: provider, amount, payment_id, method.
 * Returns true, or false when the rooms were taken meanwhile (booking becomes payment_conflict if money was paid).
 */
function confirm_booking(array $b, array $o = []): bool
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $b = row('SELECT * FROM bookings WHERE id = ? AND property_id = ? FOR UPDATE', [$b['id'], $b['property_id']]);
        $amount = $o['amount'] ?? '0.00';
        $alreadyLive = in_array($b['status'], ['confirmed', 'checked_in', 'checked_out'], true);
        if (!$alreadyLive) {
            if (!in_array($b['status'], ['pending', 'expired', 'payment_conflict'], true) || !secure_booking_nights($b)) {
                $pdo->rollBack();
                if (to_cents($amount) > 0) mark_payment_conflict($b, 'The rooms were no longer free when the payment arrived.', $amount);
                return false;
            }
        }
        $paid = from_cents(to_cents($b['amount_paid']) + to_cents($amount));
        update_where('bookings', [
            'status' => $alreadyLive ? $b['status'] : 'confirmed', 'confirmed_at' => $b['confirmed_at'] ?? now(),
            'commission_rate_snapshot' => $alreadyLive ? $b['commission_rate_snapshot'] : plan_commission_rate((int)$b['property_id']), 'hold_expires_at' => null, 'awaiting_approval' => 0,
            'payment_method' => $o['method'] ?? $o['provider'] ?? $b['payment_method'], 'amount_paid' => $paid,
            'payment_status' => payment_status_for($paid, $b['deposit_due'], $b['total']), 'updated_at' => now(),
        ], 'id = ? AND property_id = ?', [$b['id'], $b['property_id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $b = reload_booking($b);
    promo_uses_set($b, 'used');
    stats_refresh_booking($b);
    log_activity('booking.confirmed', ['property_id' => (int)$b['property_id'], 'entity_type' => 'booking', 'entity_id' => (int)$b['id'],
        'meta' => ['reference' => $b['reference'], 'via' => $o['provider'] ?? $o['method'] ?? 'manual', 'amount' => $amount]]);
    if (empty($alreadyLive)) {
        queue_guest_email($b, 'confirmation');
        queue_owner_email($b, 'new_booking');
    }
    return true;
}

function mark_payment_conflict(array $b, string $why, string $amount): void
{
    $paid = from_cents(to_cents($b['amount_paid']) + to_cents($amount));
    q("UPDATE bookings SET status = 'payment_conflict', amount_paid = ?, payment_status = ?, hold_expires_at = NULL, updated_at = NOW() WHERE id = ? AND property_id = ?",
        [$paid, payment_status_for($paid, $b['deposit_due'], $b['total']), $b['id'], $b['property_id']]);
    $b = reload_booking($b);
    log_activity('payment.conflict', ['property_id' => (int)$b['property_id'], 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference'], 'why' => $why, 'amount' => $amount]]);
    queue_conflict_alerts($b, $why);
}

// Guest chose pay at property / bank transfer. Auto-confirm (pay at property only, if the owner switched it on) or wait for approval.
function choose_manual_payment(array $b, string $provider): bool
{
    $p = booking_property($b);
    if ($provider === 'pay_at_property' && $p['auto_confirm_pay_at_property']) return confirm_booking($b, ['provider' => $provider]);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $b = row('SELECT * FROM bookings WHERE id = ? AND property_id = ? FOR UPDATE', [$b['id'], $b['property_id']]);
        if ($b['status'] !== 'pending' || !secure_booking_nights($b, 'booking_hold')) { $pdo->rollBack(); return false; }
        update_where('bookings', ['awaiting_approval' => 1, 'hold_expires_at' => null, 'payment_method' => $provider, 'updated_at' => now()], 'id = ? AND property_id = ?', [$b['id'], $b['property_id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $b = reload_booking($b);
    log_activity('booking.awaiting_approval', ['property_id' => (int)$b['property_id'], 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference'], 'via' => $provider]]);
    queue_guest_email($b, 'request_received');
    queue_owner_email($b, 'approval_needed');
    return true;
}

// Frees the dates and sets a final status (expired after a failed payment, or cancelled).
function release_booking(array $b, string $status, ?string $by = null, ?string $reason = null): array
{
    q('DELETE FROM availability_blocks WHERE property_id = ? AND booking_id = ?', [$b['property_id'], $b['id']]);
    $data = ['status' => $status, 'hold_expires_at' => null, 'awaiting_approval' => 0, 'updated_at' => now()];
    if ($status === 'cancelled') $data += ['cancelled_at' => now(), 'cancelled_by' => $by, 'cancel_reason' => $reason ? mb_substr($reason, 0, 255) : null];
    update_where('bookings', $data, 'id = ? AND property_id = ?', [$b['id'], $b['property_id']]);
    $b = reload_booking($b);
    if (in_array($status, ['cancelled', 'expired'], true)) promo_uses_set($b, 'released');
    stats_refresh_booking($b);
    return $b;
}

function cancel_booking(array $b, string $by, ?string $reason = null): array
{
    $b = release_booking($b, 'cancelled', $by, $reason);
    log_activity('booking.cancelled', ['property_id' => (int)$b['property_id'], 'user_id' => $by === 'guest' ? null : (current_user()['id'] ?? null),
        'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference'], 'by' => $by, 'reason' => $reason]]);
    queue_guest_email($b, 'cancelled');
    queue_owner_email($b, 'cancelled');
    return $b;
}

// Guests may cancel online until guest_cancel_days before check-in (NULL = never online).
function guest_can_cancel(array $b, array $p): bool
{
    if (!in_array($b['status'], ['pending', 'confirmed'], true) || $p['guest_cancel_days'] === null) return false;
    return property_today($p) <= date('Y-m-d', strtotime($b['check_in'] . ' -' . (int)$p['guest_cancel_days'] . ' days'));
}

function record_payment(array $b, string $amount, string $method, ?string $note, ?int $userId): array
{
    insert('payments', ['property_id' => $b['property_id'], 'booking_id' => $b['id'], 'provider' => 'manual', 'amount' => $amount, 'currency' => $b['currency'],
        'status' => 'success', 'method' => $method, 'note' => $note, 'recorded_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    $paid = from_cents(to_cents($b['amount_paid']) + to_cents($amount));
    update_where('bookings', ['amount_paid' => $paid, 'payment_status' => payment_status_for($paid, $b['deposit_due'], $b['total']), 'updated_at' => now()],
        'id = ? AND property_id = ?', [$b['id'], $b['property_id']]);
    log_activity('payment.recorded', ['property_id' => (int)$b['property_id'], 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference'], 'amount' => $amount, 'method' => $method, 'note' => $note]]);
    return reload_booking($b);
}

/**
 * PayHere notify_url handler (server to server). Returns [http_status, text].
 * Never trusts anything but a valid md5sig from the property's own merchant secret.
 */
function process_payhere_notification(array $post): array
{
    $ref = is_string($post['order_id'] ?? null) ? $post['order_id'] : '';
    $b = is_valid_reference($ref) ? row('SELECT * FROM bookings WHERE reference = ?', [$ref]) : null;
    if (!$b) { log_activity('payment.unknown_order', ['user_id' => null, 'meta' => ['order_id' => mb_substr($ref, 0, 40)]]); return [404, 'Unknown order']; }
    $p = booking_property($b);
    $g = gateway_for($p, 'payhere');
    $v = $g ? $g->verifyNotification($post) : ['valid' => false, 'error' => 'PayHere is not set up.'];
    $raw = e_json(array_diff_key($post, ['md5sig' => 1]) + ['md5sig' => '…']);
    if (!$v['valid']) {
        log_activity('payment.invalid_notification', ['property_id' => (int)$p['id'], 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $ref, 'error' => $v['error']]]);
        return [400, 'Invalid notification'];
    }
    return apply_gateway_payment($b, $p, 'payhere', $v, $raw, is_string($post['method'] ?? null) ? mb_substr($post['method'], 0, 30) : null);
}

/**
 * Records an already VERIFIED gateway payment and moves the booking. $v = a gateway's verifyNotification() result.
 * $retryable: a failed payment may still succeed later under the same payment id. Returns [http_status, text].
 */
function apply_gateway_payment(array $b, array $p, string $provider, array $v, string $raw, ?string $method, bool $retryable = false): array
{
    $ref = $b['reference'];
    $pid = $v['payment_id'] !== '' ? $v['payment_id'] : null;

    // Idempotency: one row per provider payment id; a final status is processed once only.
    $existing = $pid ? row("SELECT * FROM payments WHERE provider = ? AND provider_payment_id = ?", [$provider, $pid]) : null;
    $finals = $retryable ? ['success', 'rejected', 'chargedback'] : ['success', 'failed', 'cancelled', 'rejected', 'chargedback'];
    if ($existing && in_array($existing['status'], $finals, true) && !($existing['status'] === 'success' && $v['status'] === 'chargedback')) {
        return [200, 'Already processed'];
    }
    $status = $v['status'];
    $expected = to_cents($b['deposit_due']) > 0 ? $b['deposit_due'] : $b['total'];
    $mismatch = $status === 'success' && (to_cents($v['amount']) !== to_cents($expected) || strtoupper($v['currency']) !== strtoupper($b['currency']));
    $rowStatus = $mismatch ? 'rejected' : $status;
    $data = ['property_id' => $b['property_id'], 'booking_id' => $b['id'], 'provider' => $provider, 'provider_payment_id' => $pid, 'amount' => from_cents(to_cents($v['amount'])),
        'currency' => mb_substr($v['currency'] ?: $b['currency'], 0, 3), 'status' => $rowStatus, 'method' => $method,
        'raw_payload' => $raw, 'updated_at' => now()];
    if ($existing) update_where('payments', $data, 'id = ?', [$existing['id']]);
    else insert('payments', $data + ['created_at' => now()]);

    if ($mismatch) {
        log_activity('payment.amount_mismatch', ['property_id' => (int)$p['id'], 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'],
            'meta' => ['reference' => $ref, 'paid' => $v['amount'] . ' ' . $v['currency'], 'expected' => $expected . ' ' . $b['currency']]]);
        mark_payment_conflict($b, "Paid {$v['amount']} {$v['currency']} but {$expected} {$b['currency']} was due.", '0.00');
        return [200, 'Amount mismatch recorded'];
    }
    switch ($status) {
        case 'success':
            confirm_booking($b, ['provider' => $provider, 'amount' => from_cents(to_cents($v['amount']))]);
            return [200, 'OK'];
        case 'pending':
            return [200, 'Pending'];
        case 'chargedback':
            log_activity('payment.chargeback', ['property_id' => (int)$p['id'], 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $ref]]);
            queue_conflict_alerts($b, PAYMENT_GATEWAYS[$provider]['name'] . ' reported a chargeback for this booking.');
            return [200, 'Chargeback recorded'];
        default: // failed or cancelled → free the dates
            if ($retryable) { // the guest can try another card on the same page, so the hold runs on
                log_activity('payment.declined', ['property_id' => (int)$p['id'], 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $ref, 'provider' => $provider]]);
                return [200, 'Declined'];
            }
            if ($b['status'] === 'pending') {
                $b = release_booking($b, 'expired');
                log_activity('payment.failed', ['property_id' => (int)$p['id'], 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $ref, 'status' => $status]]);
                queue_guest_email($b, 'payment_failed');
            }
            return [200, 'Released'];
    }
}

/**
 * payments.lk webhook. Returns [http_status, text]. Trusts only a valid signature made with this property's own signing secret.
 * Other sales on the same payments.lk account reach this address too: they are acknowledged and ignored.
 */
function process_payments_lk_event(int $propertyId, string $raw, string $signature): array
{
    $p = row('SELECT * FROM properties WHERE id = ?', [$propertyId]);
    $g = $p ? gateway_for($p, 'payments_lk') : null;
    if (!$g instanceof PaymentsLkGateway) return [404, 'Not set up'];
    $v = $g->verifyNotification(['raw' => $raw, 'signature' => $signature]);
    if (!$v['valid']) {
        log_activity('payment.invalid_notification', ['property_id' => $propertyId, 'user_id' => null, 'meta' => ['provider' => 'payments_lk', 'error' => $v['error']]]);
        return [400, 'Invalid notification'];
    }
    if (!in_array($v['type'], ['payment.succeeded', 'payment.failed'], true)) return [200, 'Ignored'];
    return apply_payments_lk_payment($p, $g, $v, e_json(json_decode($raw, true)));
}

// Shared by the webhook and the return page. $v is verified (signature) or was read from the API with the property's key.
function apply_payments_lk_payment(array $p, PaymentsLkGateway $g, array $v, string $raw): array
{
    if ($v['mode'] !== $g->mode()) {
        log_activity('payment.wrong_mode', ['property_id' => (int)$p['id'], 'user_id' => null, 'meta' => ['provider' => 'payments_lk', 'mode' => mb_substr($v['mode'], 0, 10)]]);
        return [200, 'Ignored: other mode'];
    }
    $b = is_valid_reference($v['order_id']) ? row('SELECT * FROM bookings WHERE property_id = ? AND reference = ?', [$p['id'], $v['order_id']]) : null;
    if (!$b || $v['payment_id'] === '') return [200, 'Ignored: not a booking'];
    // The webhook and the return page can arrive together: one at a time per payment.
    $lock = 'plk:' . substr(hash('sha256', $v['payment_id']), 0, 40);
    if ((int)val('SELECT GET_LOCK(?, 10)', [$lock]) !== 1) return [503, 'Busy'];
    try {
        return apply_gateway_payment(reload_booking($b), $p, 'payments_lk', $v, $raw, $v['method'], true);
    } finally {
        val('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

// Return page: if the webhook has not arrived yet, ask payments.lk about the checkout. Never trusts the URL itself.
function check_payments_lk_return(array $b, array $p, string $checkoutId): array
{
    $g = gateway_for($p, 'payments_lk');
    if (!$g instanceof PaymentsLkGateway) return $b;
    try {
        $v = $g->fetchCheckout($checkoutId);
        if ($v && $v['status'] === 'success' && $v['order_id'] === $b['reference']) apply_payments_lk_payment($p, $g, $v, e_json($v['payment']));
    } catch (Throwable $e) {
        error_log('payments.lk return check: ' . $e->getMessage()); // the webhook is still the main route
    }
    return reload_booking($b);
}

// Absolute guest link for a property (custom domain if verified, else the platform URL).
function guest_url(array $p, string $path = ''): string
{
    $d = val('SELECT domain FROM property_domains WHERE property_id = ? AND verified_at IS NOT NULL ORDER BY is_primary DESC, id LIMIT 1', [$p['id']]);
    return $d ? 'https://' . $d . $path : app_url('/' . $p['slug'] . $path);
}

/**
 * Manual booking from the dashboard (walk-in, phone, WhatsApp). Uses the same availability and pricing engines.
 * $override = ['total' => '...', 'reason' => '...'] or null. Returns the confirmed booking.
 */
function create_manual_booking(array $property, array $search, array $selection, array $guest, ?array $override = null, array $opts = []): array
{
    $b = create_hold($property, $search, $selection, $guest, 'manual', $opts + ['enforce_lead' => false]);
    if ($override) {
        $pb = json_decode((string)$b['price_breakdown'], true);
        $pb['engine_total'] = $pb['total'];
        $pb['override_total'] = $override['total'];
        update_where('bookings', ['total' => $override['total'], 'deposit_due' => '0.00', 'balance_due' => $override['total'], 'override_reason' => $override['reason'],
            'price_breakdown' => e_json($pb)], 'id = ? AND property_id = ?', [$b['id'], $b['property_id']]);
        log_activity('booking.price_override', ['property_id' => (int)$property['id'], 'entity_type' => 'booking', 'entity_id' => (int)$b['id'],
            'meta' => ['reference' => $b['reference'], 'engine_total' => $pb['engine_total'], 'total' => $override['total'], 'reason' => $override['reason']]]);
    } else {
        update_where('bookings', ['deposit_due' => '0.00', 'balance_due' => $b['total']], 'id = ? AND property_id = ?', [$b['id'], $b['property_id']]);
    }
    $b = reload_booking($b);
    confirm_booking($b, ['method' => 'manual']);
    return reload_booking($b);
}

// Plan commission rate frozen on the booking when it is confirmed (null = plan without commission).
function plan_commission_rate(int $propertyId): ?string
{
    $r = val('SELECT pl.commission_percent FROM properties p JOIN plans pl ON pl.id = p.plan_id WHERE p.id = ?', [$propertyId]);
    return $r === false || $r === null ? null : (string)$r;
}

/**
 * Guest enters (or removes, with '') a promo code on the Review step of a live hold. Re-prices with the same rooms, guests,
 * extra beds and add-ons. Returns [booking, error or null, note or null].
 */
function apply_promo_code(array $b, string $code): array
{
    $p = booking_property($b);
    $pid = (int)$p['id'];
    $rooms = [];
    foreach (rows('SELECT br.*, rt.id AS rt_id FROM booking_rooms br JOIN room_types rt ON rt.id = br.room_type_id AND rt.property_id = br.property_id WHERE br.property_id = ? AND br.booking_id = ? ORDER BY br.id', [$pid, $b['id']]) as $r) {
        $rooms[] = ['room_type' => row('SELECT * FROM room_types WHERE id = ? AND property_id = ?', [$r['room_type_id'], $pid]), 'adults' => (int)$r['adults'], 'children' => (int)$r['children'],
            'infants' => (int)$r['infants'], 'extra_beds' => (int)$r['extra_beds']];
    }
    $sel = [];
    foreach (booking_addon_rows($b) as $a) if ($a['addon_id']) $sel[(int)$a['addon_id']] = ['qty' => $a['pricing_type'] === 'per_item' ? (int)$a['quantity'] : 1, 'info' => json_decode((string)$a['info'], true) ?: []];
    $guests = array_sum(array_map(fn($x) => $x['adults'] + $x['children'], $rooms));
    $price = price_booking($p, $b['check_in'], $b['check_out'], $rooms, ['addons' => $sel, 'promo_code' => $code, 'email' => $b['guest_email'], 'guests' => $guests, 'enforce_lead' => false]);
    if (trim($code) !== '' && $price['promo_error']) return [$b, $price['promo_error'], null];
    $promoCode = null;
    foreach ($price['discounts'] as $d) if ($d['code']) $promoCode = $d['code'];
    update_where('bookings', ['subtotal' => $price['subtotal'], 'discount' => $price['discount'], 'addons_total' => $price['addons_total'], 'service_charge' => $price['service_charge'],
        'vat' => $price['vat'], 'taxes' => from_cents(to_cents($price['service_charge']) + to_cents($price['vat'])), 'total' => $price['total'],
        'deposit_due' => $price['deposit_due'], 'balance_due' => $price['balance_due'], 'promo_code' => $promoCode, 'promotion_id' => $price['discounts'][0]['id'] ?? null,
        'price_breakdown' => e_json($price), 'updated_at' => now()], 'id = ? AND property_id = ?', [$b['id'], $pid]);
    q('DELETE FROM promotion_uses WHERE property_id = ? AND booking_id = ?', [$pid, $b['id']]);
    foreach ($price['discounts'] as $d) insert('promotion_uses', ['property_id' => $pid, 'promotion_id' => $d['id'], 'booking_id' => $b['id'], 'email' => mb_strtolower($b['guest_email']),
        'discount' => $d['amount'], 'status' => 'held', 'created_at' => now()]);
    log_activity('booking.promo_applied', ['property_id' => $pid, 'user_id' => null, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'],
        'meta' => ['reference' => $b['reference'], 'code' => $promoCode, 'discount' => $price['discount'], 'total' => $price['total']]]);
    return [reload_booking($b), null, $price['promo_note']];
}
