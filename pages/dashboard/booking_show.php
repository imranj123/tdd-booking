<?php
declare(strict_types=1);

// One booking: details, payments, notes, emails and actions (route post_perm = bookings.manage).
$pid = tenant_id();
$p = current_property();
$b = scoped_find('bookings', (int)$params['id']);
if (!$b) abort(404);
$self = '/dashboard/bookings/' . (int)$b['id'];
$today = property_today($p);
$uid = (int)current_user()['id'];

if (is_post()) {
    $do = post('do');
    $log = fn(string $a, array $m = []) => log_activity($a, ['property_id' => $pid, 'entity_type' => 'booking', 'entity_id' => (int)$b['id'], 'meta' => ['reference' => $b['reference']] + $m]);
    switch ($do) {
        case 'approve':
            if ($b['status'] === 'pending' && $b['awaiting_approval']) {
                confirm_booking($b, ['method' => $b['payment_method'] ?: 'manual']) ? flash('Booking confirmed. The guest has been emailed.') : flash('The rooms are no longer free, so this booking could not be confirmed.', 'err');
            }
            break;
        case 'resolve_conflict': // payment_conflict → try to confirm again (e.g. after moving another booking)
            if ($b['status'] === 'payment_conflict') {
                confirm_booking($b, ['method' => $b['payment_method'] ?: 'payhere']) ? flash('Booking confirmed.') : flash('The rooms are still taken. Contact the guest to move or refund them.', 'err');
            }
            break;
        case 'decline':
        case 'cancel':
            if (in_array($b['status'], ['pending', 'confirmed', 'payment_conflict'], true)) {
                $reason = mb_substr(post('reason'), 0, 255);
                if ($reason === '') { flash('Enter a reason for cancelling.', 'err'); break; }
                cancel_booking($b, 'property', $reason);
                flash('Booking cancelled and its dates are free again.' . (to_cents($b['amount_paid']) > 0 ? ' Refund the guest yourself, then record the refund here.' : ''));
            }
            break;
        case 'request_approve':
        case 'request_decline':
            $req = scoped_rows('booking_change_requests', 'id = ? AND booking_id = ?', [(int)post('request'), $b['id']])[0] ?? null;
            if ($req) {
                [, $err] = decide_change_request($p, $b, $req, $do === 'request_approve', post('reason') ?: null, $uid);
                $err ? flash($err, 'err') : flash($do === 'request_approve' ? 'Change approved and the guest emailed.' : 'Request declined and the guest emailed.');
            }
            break;
        case 'order_accept':
        case 'order_decline':
            $o = scoped_rows('addon_orders', 'id = ? AND booking_id = ?', [(int)post('order'), $b['id']])[0] ?? null;
            if ($o) {
                $err = decide_addon_order($p, $b, $o, $do === 'order_accept', $uid);
                if ($err) flash($err, 'err');
                else { $log('addon.order_decided', ['order' => (int)$o['id'], 'accepted' => $do === 'order_accept']); flash($do === 'order_accept' ? 'Extra added. The booking total went up; collect it with the balance.' : 'Request declined.'); }
            }
            break;
        case 'voucher':
            if (!feature_on('gift_vouchers', $pid)) break;
            [$used, $verr] = redeem_gift_voucher($p, $b, post('code'), post('amount') ?: null, $uid);
            $verr ? flash($verr, 'err') : flash('Voucher used: ' . money($used, $b['currency']) . ' recorded as paid.');
            break;
        case 'slip_accept':
        case 'slip_reject':
            if (!feature_on('payment_slips', $pid)) break;
            $slip = scoped_rows('payment_slips', 'id = ? AND booking_id = ?', [(int)post('slip'), $b['id']])[0] ?? null;
            if ($slip) {
                $err = decide_payment_slip($b, $slip, $do === 'slip_accept', post('amount'), $uid);
                $err ? flash($err, 'err') : flash($do === 'slip_accept' ? 'Payment recorded from the slip.' : 'Slip marked as not accepted.');
            }
            break;
        case 'check_in':
            if ($b['status'] === 'confirmed' && $b['check_in'] <= $today) {
                update_where('bookings', ['status' => 'checked_in', 'checked_in_at' => now(), 'updated_at' => now()], 'id = ? AND property_id = ?', [$b['id'], $pid]);
                $log('booking.checked_in');
                flash('Guest checked in.');
            } else flash('Only confirmed bookings can be checked in, from the check-in date.', 'err');
            break;
        case 'check_out':
            if ($b['status'] === 'checked_in') {
                update_where('bookings', ['status' => 'checked_out', 'checked_out_at' => now(), 'updated_at' => now()], 'id = ? AND property_id = ?', [$b['id'], $pid]);
                $log('booking.checked_out');
                housekeeping_after_checkout($b);
                flash('Guest checked out.');
            }
            break;
        case 'no_show':
            if ($b['status'] === 'confirmed' && $b['check_in'] <= $today) {
                release_booking($b, 'no_show');
                $log('booking.no_show');
                flash('Marked as no-show. The remaining nights are free again.');
            }
            break;
        case 'payment':
            $amount = post('amount');
            $method = post('method');
            if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount) || to_cents($amount) <= 0) { flash('Enter the amount received.', 'err'); break; }
            if (!isset(MANUAL_ENTRY_METHODS[$method])) { flash('Choose how it was paid.', 'err'); break; }
            record_payment($b, from_cents(to_cents($amount)), $method, mb_substr(post('note'), 0, 255) ?: null, $uid);
            flash('Payment recorded.');
            break;
        case 'refund': // writes down a refund the property made itself; owners and managers only
            if (!can('bookings.override')) abort(403);
            $amount = post('amount');
            if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount)) { flash('Enter the amount you refunded.', 'err'); break; }
            [, $err] = record_refund($b, (int)post('payment_id'), from_cents(to_cents($amount)), mb_substr(post('note'), 0, 255), $uid);
            $err ? flash($err, 'err') : flash('Refund recorded.');
            break;
        case 'note':
            $body = mb_substr(post('body'), 0, 2000);
            if ($body !== '') { scoped_insert('booking_notes', ['booking_id' => $b['id'], 'user_id' => $uid, 'body' => $body, 'created_at' => now()]); $log('booking.note_added'); }
            break;
        case 'resend':
            queue_guest_email($b, in_array($b['status'], ['confirmed', 'checked_in', 'checked_out'], true) ? 'confirmation' : 'request_received');
            $log('booking.email_resent');
            flash('Email sent to the guest.');
            break;
        case 'addon_add':
            if (in_array($b['status'], ['pending', 'confirmed', 'checked_in'], true)) {
                $aid = (int)post('addon_id');
                $all = active_addons($pid);
                if (!isset($all[$aid])) { flash('Pick an add-on.', 'err'); break; }
                $info = [];
                foreach (addon_info_fields($all[$aid]) as $lbl) { $v = trim((string)($_POST['info'][$lbl] ?? '')); $info[$lbl] = $v === '' ? '—' : $v; }
                $rtIds = array_map('intval', array_column(scoped_rows('booking_rooms', 'booking_id = ?', [$b['id']]), 'room_type_id'));
                $res = addons_price($p, $b['check_in'], $b['check_out'], (int)$b['adults'] + (int)$b['children'], $rtIds, [$aid => ['qty' => max(1, (int)post('qty')), 'info' => $info]], false);
                if ($res['errors']) { flash(implode(' ', $res['errors']), 'err'); break; }
                booking_addon_add($b, $res['lines'][0]);
                flash('Add-on added. The booking total has changed.');
            }
            break;
        case 'addon_remove':
            if (in_array($b['status'], ['pending', 'confirmed', 'checked_in'], true)) {
                booking_addon_remove($b, (int)post('line_id'));
                flash('Add-on removed. The booking total has changed.');
            }
            break;
    }
    redirect($self);
}

$rooms = rows('SELECT br.*, rt.name AS type_name, u.name AS unit_name FROM booking_rooms br JOIN room_types rt ON rt.id = br.room_type_id AND rt.property_id = br.property_id
    LEFT JOIN units u ON u.id = br.unit_id AND u.property_id = br.property_id WHERE br.property_id = ? AND br.booking_id = ? ORDER BY br.id', [$pid, $b['id']]);
$payments = scoped_rows('payments', 'booking_id = ?', [$b['id']], 'id');
$notes = rows('SELECT n.*, u.name AS user_name FROM booking_notes n LEFT JOIN users u ON u.id = n.user_id WHERE n.property_id = ? AND n.booking_id = ? ORDER BY n.id DESC', [$pid, $b['id']]);
$emails = scoped_rows('email_log', 'booking_id = ?', [$b['id']], 'id');
$history = rows("SELECT a.action, a.created_at, u.name AS user_name FROM activity_logs a LEFT JOIN users u ON u.id = a.user_id
    WHERE a.property_id = ? AND a.entity_type = 'booking' AND a.entity_id = ? ORDER BY a.id DESC LIMIT 30", [$pid, $b['id']]);
$pb = json_decode((string)$b['price_breakdown'], true) ?: null;
$balance = from_cents(to_cents($b['total']) - to_cents($b['amount_paid']));
$manage = can('bookings.manage');
$btn = fn(string $do, string $label, string $cls = '', string $confirm = '') => '<form method="post" action="' . h($self) . '" class="inline"' . ($confirm ? ' data-confirm="' . h($confirm) . '"' : '') . '>'
    . csrf_field() . '<input type="hidden" name="do" value="' . h($do) . '"><button class="btn ' . h($cls) . '" type="submit">' . h($label) . '</button></form>';

layout_start('Booking ' . $b['reference'], ['zone' => 'dashboard']);
page_head($b['reference'], $b['guest_name'] . ' · ' . nice_date($b['check_in']) . ' → ' . nice_date($b['check_out']),
    '<a class="btn ghost" href="/dashboard/bookings">All bookings</a> <a class="btn ghost" href="/dashboard/calendar?start=' . h($b['check_in']) . '">Calendar</a>');
?>
<div class="stat-row">
  <div class="stat"><span>Status</span><b><?= booking_status_badge($b) ?></b></div>
  <div class="stat"><span>Total</span><b><?= h(money($b['total'], $b['currency'])) ?></b></div>
  <div class="stat"><span>Paid</span><b><?= h(money($b['amount_paid'], $b['currency'])) ?></b></div>
  <div class="stat"><span>Balance</span><b><?= h(money($balance, $b['currency'])) ?></b></div>
</div>

<?php if ($b['awaiting_approval'] && $b['approval_expires_at'] && to_cents($b['amount_paid']) === 0): ?>
  <div class="flash warn" role="status">Approve or decline before <b><?= h(nice_datetime($b['approval_expires_at'])) ?></b>. After that the request ends and the dates are free again.</div>
<?php endif; ?>
<?php if ($b['status'] === 'payment_conflict'): ?>
  <div class="flash err" role="alert"><b>Payment conflict.</b> The guest paid, but the rooms were no longer free (or the amount was wrong). Contact the guest to move the stay or refund them, then confirm or cancel here.</div>
<?php endif; ?>

<?php if ($manage): ?>
<section class="card">
  <h2>Actions</h2>
  <div class="public-actions">
    <?php if ($b['status'] === 'pending' && $b['awaiting_approval']) echo $btn('approve', 'Approve booking', 'pri'); ?>
    <?php if ($b['status'] === 'payment_conflict') echo $btn('resolve_conflict', 'Try to confirm again', 'pri'); ?>
    <?php if ($b['status'] === 'confirmed' && $b['check_in'] <= $today) echo $btn('check_in', 'Check in', 'pri') . $btn('no_show', 'Mark no-show', 'ghost', 'Mark as no-show and free the dates?'); ?>
    <?php if ($b['status'] === 'checked_in') echo $btn('check_out', 'Check out', 'pri'); ?>
    <?php if ($b['guest_email'] && !in_array($b['status'], ['expired', 'cancelled'], true)) echo $btn('resend', 'Resend email to guest', 'ghost'); ?>
    <?php if (feature_on('booking_changes', $pid) && !booking_change_problem($b)): ?><a class="btn ghost" href="<?= h($self) ?>/change">Change dates or rooms</a><?php endif; ?>
  </div>
  <?php if (in_array($b['status'], ['pending', 'confirmed', 'payment_conflict'], true)): ?>
  <details class="policy"><summary><?= $b['awaiting_approval'] ? 'Decline' : 'Cancel' ?> this booking</summary>
    <form method="post" action="<?= h($self) ?>" class="form" data-confirm="Cancel this booking and free its dates?">
      <?= csrf_field() ?><input type="hidden" name="do" value="cancel">
      <?= field('reason', ['label' => 'Reason (the guest sees this in the email log only)', 'required' => true, 'maxlen' => 255], '') ?>
      <?php if (to_cents($b['amount_paid']) > 0): ?><p class="small muted">Refunds are not automatic. Refund the guest from your gateway or by hand, then record it under Payments.</p><?php endif; ?>
      <button class="btn danger" type="submit">Cancel booking</button>
    </form>
  </details>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php $req = open_change_request($b); if ($req && $manage):
  $stay = ['check_in' => $req['check_in'], 'check_out' => $req['check_out'], 'nights' => count(date_range($req['check_in'], $req['check_out'])), 'adults' => (int)$req['adults'], 'children' => (int)$req['children'], 'selection' => booking_selection($b)];
  [$rp, $rerr] = booking_change_preview($p, $b, $stay, true); ?>
<section class="card"><h2>The guest asked for a change</h2>
  <p><b><?= h(nice_date($req['check_in'])) ?> → <?= h(nice_date($req['check_out'])) ?></b> · <?= (int)$req['adults'] ?> adults<?= $req['children'] ? ', ' . (int)$req['children'] . ' children' : '' ?>
  <?= $req['message'] ? '<br>“' . nl2br(h($req['message'])) . '”' : '' ?></p>
  <?php if ($rp): ?><p>New total <b><?= h(money($rp['new_total'], $b['currency'])) ?></b> (now <?= h(money($b['total'], $b['currency'])) ?>). The rooms are free right now.</p><?php else: ?><p class="flash err"><?= h($rerr) ?></p><?php endif; ?>
  <div class="public-actions"><?php if ($rp): ?><form method="post" action="<?= h($self) ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="request_approve"><input type="hidden" name="request" value="<?= (int)$req['id'] ?>"><button class="btn pri" type="submit">Approve</button></form><?php endif; ?>
  <form method="post" action="<?= h($self) ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="request_decline"><input type="hidden" name="request" value="<?= (int)$req['id'] ?>"><input name="reason" maxlength="255" placeholder="Reason (optional)" aria-label="Reason for declining"><button class="btn ghost" type="submit">Decline</button></form></div>
</section>
<?php endif; ?>

<div class="g-grid">
  <section class="card">
    <h2>Guest &amp; stay</h2>
    <dl class="facts">
      <div><dt>Guest</dt><dd><?= $b['guest_id'] && feature_on('guest_crm', $pid) ? '<a href="/dashboard/guests/' . (int)$b['guest_id'] . '">' . h($b['guest_name']) . '</a>' : h($b['guest_name']) ?><br><a href="mailto:<?= h($b['guest_email']) ?>"><?= h($b['guest_email']) ?></a><br><?= h($b['guest_phone']) ?><?= $b['guest_country'] ? '<br>' . h($b['guest_country']) : '' ?></dd></div>
      <div><dt>Stay</dt><dd><?= h(nice_date($b['check_in'])) ?> → <?= h(nice_date($b['check_out'])) ?><br><?= (int)$b['nights'] ?> nights · <?= (int)$b['adults'] ?> adults<?= $b['children'] ? ', ' . (int)$b['children'] . ' children' : '' ?></dd></div>
      <div><dt>Source</dt><dd><?= h(booking_source_label($b)) ?><?= $b['payment_method'] ? ' · ' . h(PAYMENT_GATEWAYS[$b['payment_method']]['name'] ?? MANUAL_PAYMENT_METHODS[$b['payment_method']] ?? $b['payment_method']) : '' ?></dd></div>
      <div><dt>Booked</dt><dd><?= h(nice_datetime($b['created_at'])) ?><?= $b['confirmed_at'] ? '<br><small class="muted">confirmed ' . h(nice_datetime($b['confirmed_at'])) . '</small>' : '' ?></dd></div>
    </dl>
    <h3>Rooms</h3>
    <ul><?php foreach ($rooms as $r): ?><li><?= h($r['type_name']) ?><?= $r['unit_name'] ? ' · <b>' . h($r['unit_name']) . '</b>' : '' ?> — <?= h(money($r['line_total'], $b['currency'])) ?></li><?php endforeach; ?></ul>
    <?php if ($b['special_requests']): ?><p><b>Requests:</b> <?= nl2br(h($b['special_requests'])) ?></p><?php endif; ?>
    <?php if ($b['override_reason']): ?><p class="small"><b>Price override:</b> <?= h($b['override_reason']) ?><?= isset($pb['engine_total']) ? ' (engine price ' . h(money($pb['engine_total'], $b['currency'])) . ')' : '' ?></p><?php endif; ?>
    <?php if ($b['cancel_reason']): ?><p class="small"><b>Cancelled by <?= h($b['cancelled_by']) ?>:</b> <?= h($b['cancel_reason']) ?></p><?php endif; ?>
    <h3>Add-ons</h3>
    <?php $addonLines = booking_addon_rows($b); $canEditAddons = can('bookings.manage') && in_array($b['status'], ['pending', 'confirmed', 'checked_in'], true); ?>
    <?php if (!$addonLines): ?><p class="muted small">None.</p><?php else: ?><ul class="addon-lines">
      <?php foreach ($addonLines as $l): $info = json_decode((string)$l['info'], true) ?: []; ?>
        <li><b><?= h($l['name']) ?></b><?= $l['pricing_type'] === 'per_item' && (int)$l['quantity'] > 1 ? ' × ' . (int)$l['quantity'] : '' ?> — <?= h(money($l['total'], $b['currency'])) ?>
          <?php foreach ($info as $k => $v): ?><br><small class="muted"><?= h($k) ?>: <?= h((string)$v) ?></small><?php endforeach; ?>
          <?php if ($canEditAddons): ?><form method="post" action="<?= h($self) ?>" class="inline" data-confirm="Remove this add-on? The booking total will go down."><?= csrf_field() ?><input type="hidden" name="do" value="addon_remove"><input type="hidden" name="line_id" value="<?= (int)$l['id'] ?>"><button class="link-btn" type="submit">Remove</button></form><?php endif; ?></li>
      <?php endforeach; ?></ul><?php endif; ?>
    <?php if ($canEditAddons && ($offer = active_addons($pid))): ?>
      <details><summary>Add an add-on</summary>
      <form method="post" action="<?= h($self) ?>" class="form"><?= csrf_field() ?><input type="hidden" name="do" value="addon_add">
        <div class="grid-2"><div class="field"><label for="addon_id">Add-on</label><select id="addon_id" name="addon_id"><?php foreach ($offer as $a): ?><option value="<?= (int)$a['id'] ?>"><?= h($a['name'] . ' — ' . money($a['price'], $b['currency']) . ADDON_PRICE_SUFFIX[$a['pricing_type']]) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="addon_qty">Quantity (per-item add-ons)</label><input id="addon_qty" type="number" name="qty" min="1" max="50" value="1"></div></div>
        <p class="muted small">Details like flight numbers can be added in a note. The total, service charge and VAT update straight away.</p>
        <button class="btn ghost" type="submit">Add to booking</button>
      </form></details>
    <?php endif; ?>
    <?php $orders = feature_on('addon_upsell', $pid) ? rows("SELECT o.*, a.name FROM addon_orders o JOIN addons a ON a.id = o.addon_id AND a.property_id = o.property_id WHERE o.property_id = ? AND o.booking_id = ? ORDER BY o.id DESC", [$pid, $b['id']]) : []; ?>
    <?php if ($orders): ?><h3>Extras the guest asked for</h3><ul class="addon-lines">
      <?php foreach ($orders as $o): $oi = json_decode((string)$o['info'], true) ?: []; ?>
        <li><b><?= h($o['name']) ?></b><?= (int)$o['quantity'] > 1 ? ' × ' . (int)$o['quantity'] : '' ?> — <?= h(money($o['total'], $b['currency'])) ?> <?= badge(ADDON_ORDER_STATUSES[$o['status']], $o['status'] === 'accepted' ? 'ok' : ($o['status'] === 'requested' ? 'warn' : '')) ?>
          <?php foreach ($oi as $k => $v): ?><br><small class="muted"><?= h($k) ?>: <?= h((string)$v) ?></small><?php endforeach; ?>
          <?php if ($o['status'] === 'requested' && can('bookings.manage')): ?><br>
            <form method="post" action="<?= h($self) ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="order" value="<?= (int)$o['id'] ?>"><button class="btn pri small" name="do" value="order_accept" type="submit">Add to booking</button> <button class="btn ghost small" name="do" value="order_decline" type="submit">Decline</button></form>
          <?php endif; ?></li>
      <?php endforeach; ?></ul><?php endif; ?>
    <?php $slips = feature_on('payment_slips', $pid) ? scoped_rows('payment_slips', 'booking_id = ?', [$b['id']], 'id DESC') : []; ?>
    <?php if ($slips): ?><h3>Bank transfer slips</h3><ul class="addon-lines">
      <?php foreach ($slips as $s): ?>
        <li><a href="/dashboard/bookings/<?= (int)$b['id'] ?>/slips/<?= (int)$s['id'] ?>" target="_blank" rel="noopener">Slip #<?= (int)$s['id'] ?> (<?= $s['mime'] === 'application/pdf' ? 'PDF' : 'photo' ?>)</a> · <?= h(nice_date(substr($s['created_at'], 0, 10))) ?>
          <?= $s['amount'] !== null ? ' · guest says ' . h(money($s['amount'], $b['currency'])) : '' ?> <?= badge(SLIP_STATUSES[$s['status']], $s['status'] === 'accepted' ? 'ok' : ($s['status'] === 'new' ? 'warn' : '')) ?>
          <?php if ($s['note']): ?><br><small class="muted"><?= h($s['note']) ?></small><?php endif; ?>
          <?php if ($s['status'] === 'new' && can('bookings.manage')): ?><br>
            <form method="post" action="<?= h($self) ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="slip" value="<?= (int)$s['id'] ?>">
              <label class="small">Amount in your bank <input type="text" name="amount" inputmode="decimal" size="10" value="<?= h((string)($s['amount'] ?? '')) ?>"></label>
              <button class="btn pri small" name="do" value="slip_accept" type="submit">Accept and record payment</button> <button class="btn ghost small" name="do" value="slip_reject" type="submit">Not received</button></form>
            <br><small class="muted">Check your own bank account first. A slip alone is not proof of payment.</small>
          <?php endif; ?></li>
      <?php endforeach; ?></ul><?php endif; ?>
    <?php if (feature_on('digital_checkin', $pid) && ($reg = booking_registration($b))): ?><h3>Online check-in</h3>
      <p><b>Arriving about <?= h(substr($reg['arrival_time'], 0, 5)) ?></b> <span class="muted small">· sent <?= h(nice_datetime($reg['updated_at'])) ?></span></p>
      <ul><?php foreach ($reg['guests'] as $g): ?><li><?= h($g['full_name']) ?><?= $g['is_child'] ? ' <span class="muted small">(child)</span>' : '' ?></li><?php endforeach; ?></ul>
      <?php if ($reg['note']): ?><p class="small"><b>Note:</b> <?= nl2br(h($reg['note'])) ?></p><?php endif; ?>
      <p class="muted small">Names are deleted <?= REGISTRATION_KEEP_DAYS ?> days after check-out.</p>
    <?php endif; ?>
    <?php if ($pb): ?><h3>Price</h3><?= price_breakdown_html($pb) ?><?php endif; ?>
  </section>

  <section class="card">
    <h2>Payments</h2>
    <?php if (!$payments): ?><p class="muted">No payments yet.</p><?php else: ?>
    <table class="table"><thead><tr><th>When</th><th>How</th><th>Status</th><th class="num">Amount</th></tr></thead><tbody>
      <?php foreach ($payments as $pay): ?><tr><td class="small"><?= h(nice_datetime($pay['created_at'])) ?></td><td class="small"><?= h($pay['provider'] === 'manual' ? (MANUAL_PAYMENT_METHODS[$pay['method']] ?? 'Manual') : (PAYMENT_GATEWAYS[$pay['provider']]['name'] ?? $pay['provider'])) ?><?= $pay['note'] ? '<br>' . h($pay['note']) : '' ?></td><td><?= badge(ucfirst($pay['status']), $pay['status'] === 'success' ? 'ok' : (in_array($pay['status'], ['pending', 'refunded'], true) ? 'warn' : 'err')) ?></td><td class="num"><?= $pay['status'] === 'refunded' ? '−' : '' ?><?= h(money($pay['amount'], $pay['currency'])) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
    <?php if ($manage && !in_array($b['status'], ['expired', 'cancelled'], true)): ?>
    <form method="post" action="<?= h($self) ?>" class="form">
      <?= csrf_field() ?><input type="hidden" name="do" value="payment">
      <h3>Record a payment</h3>
      <?= field('amount', ['label' => 'Amount (' . $b['currency'] . ')', 'required' => true], to_cents($balance) > 0 ? $balance : '') ?>
      <?= field('method', ['label' => 'Paid by', 'type' => 'select', 'options' => MANUAL_ENTRY_METHODS], 'cash') ?>
      <?= field('note', ['label' => 'Note', 'maxlen' => 255], '') ?>
      <button class="btn" type="submit">Record payment</button>
    </form>
    <?php endif; ?>
    <?php if ($manage && feature_on('gift_vouchers', $pid) && to_cents($b['total']) > to_cents($b['amount_paid']) && $b['source'] !== 'ota'): ?>
    <details class="policy"><summary>Use a gift voucher</summary>
    <form method="post" action="<?= h($self) ?>" class="form"><?= csrf_field() ?><input type="hidden" name="do" value="voucher">
      <div class="grid-2"><?= field('code', ['label' => 'Voucher code', 'required' => true, 'maxlen' => 20, 'placeholder' => 'GV-XXXXX-XXXXX'], '') ?>
      <?= field('amount', ['label' => 'Amount to use', 'help' => 'Empty = as much as the voucher and the balance allow.'], '') ?></div>
      <button class="btn" type="submit">Use voucher</button>
    </form></details>
    <?php endif; ?>
    <?php if ($manage && can('bookings.override') && ($canRefund = refundable_payments($b))): $first = reset($canRefund); ?>
    <details class="policy"><summary>Record a refund</summary>
    <form method="post" action="<?= h($self) ?>" class="form" data-confirm="Record this refund? Make sure you have already sent the money back to the guest.">
      <?= csrf_field() ?><input type="hidden" name="do" value="refund">
      <p class="small muted">This only writes the refund down. Send the money back from your own payment account first.</p>
      <?= field('payment_id', ['label' => 'Which payment', 'type' => 'select', 'options' => array_map(fn($x) => nice_date($x['created_at']) . ' · ' . money($x['amount'], $x['currency'])
          . ' (' . money(from_cents($x['left_cents']), $x['currency']) . ' left)' . ($x['status'] === 'rejected' ? ' · wrong amount' : ''), $canRefund)], (string)$first['id']) ?>
      <?= field('amount', ['label' => 'Amount refunded', 'required' => true], from_cents($first['left_cents'])) ?>
      <?= field('note', ['label' => 'Reason or reference', 'maxlen' => 255], '') ?>
      <button class="btn" type="submit">Record refund</button>
    </form></details>
    <?php endif; ?>

    <h2>Notes</h2>
    <?php if ($manage): ?>
    <form method="post" action="<?= h($self) ?>" class="form"><?= csrf_field() ?><input type="hidden" name="do" value="note">
      <?= field('body', ['label' => 'Add a note (staff only)', 'type' => 'textarea', 'rows' => 2, 'maxlen' => 2000], '') ?><button class="btn" type="submit">Add note</button></form>
    <?php endif; ?>
    <?php foreach ($notes as $n): ?><p class="small"><b><?= h($n['user_name'] ?? 'Staff') ?></b> · <span class="muted"><?= h(nice_datetime($n['created_at'])) ?></span><br><?= nl2br(h($n['body'])) ?></p><?php endforeach; ?>

    <h2>Emails</h2>
    <?php if (!$emails): ?><p class="muted small">None yet.</p><?php endif; ?>
    <?php foreach ($emails as $e): ?><p class="small"><?= badge(ucfirst($e['status']), $e['status'] === 'sent' ? 'ok' : ($e['status'] === 'failed' ? 'err' : 'warn')) ?> <?= h($e['subject']) ?><br><span class="muted">to <?= h($e['to_email']) ?> · <?= h(nice_datetime($e['sent_at'] ?? $e['created_at'])) ?></span></p><?php endforeach; ?>

    <h2>History</h2>
    <?php foreach ($history as $a): ?><p class="small"><code><?= h($a['action']) ?></code> · <?= h($a['user_name'] ?? 'System / guest') ?> · <span class="muted"><?= h(nice_datetime($a['created_at'])) ?></span></p><?php endforeach; ?>
  </section>
</div>
<?php
layout_end();
