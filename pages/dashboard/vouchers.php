<?php
declare(strict_types=1);

// Gift vouchers (feature gift_vouchers): list, sell (after the property has the money), one voucher with its uses.
$p = current_property();
$pid = tenant_id();
$uid = (int)current_user()['id'];
$id = $params['id'] ?? null;
$cur = $p['currency'];

if ($id === 'new') {
    $errors = [];
    $v = ['paid_by' => 'cash'];
    if (is_post()) {
        $v = array_map(fn($x) => is_string($x) ? $x : '', $_POST);
        [$newId, $errors] = create_gift_voucher($p, $v, $uid);
        if ($newId) {
            $voucher = scoped_find('gift_vouchers', $newId);
            if (!empty($_POST['send']) && ($to = send_gift_voucher($p, $voucher))) flash('Voucher ' . $voucher['code'] . ' created and emailed to ' . $to . '.');
            else flash('Voucher ' . $voucher['code'] . ' created.');
            redirect('/dashboard/vouchers/' . $newId);
        }
    }
    layout_start('Sell a gift voucher', ['zone' => 'dashboard', 'active' => '/dashboard/vouchers']);
    page_head('Sell a gift voucher', 'Take the money first (cash, card machine or bank transfer into your account), then create the voucher here.', '<a class="btn ghost" href="/dashboard/vouchers">Back</a>');
    if ($errors) echo '<div class="flash err" role="alert">Please fix the highlighted fields.</div>';
    ?>
    <form method="post" action="/dashboard/vouchers/new" class="card form">
      <?= csrf_field() ?>
      <div class="grid-3">
        <?= field('amount', ['label' => "Value ($cur)", 'required' => true, 'inputmode' => 'decimal'], $v['amount'] ?? '', $errors['amount'] ?? null) ?>
        <?= field('paid_by', ['label' => 'Paid to you by', 'type' => 'select', 'options' => VOUCHER_PAID_BY, 'required' => true], $v['paid_by'] ?? 'cash', $errors['paid_by'] ?? null) ?>
        <?= field('expires_on', ['label' => 'Valid until', 'type' => 'date', 'help' => 'Empty = no end date.'], $v['expires_on'] ?? date('Y-m-d', strtotime('+1 year')), $errors['expires_on'] ?? null) ?>
      </div>
      <div class="grid-2">
        <?= field('buyer_name', ['label' => 'Bought by', 'maxlen' => 150], $v['buyer_name'] ?? '') ?>
        <?= field('buyer_email', ['label' => 'Buyer email', 'type' => 'email', 'maxlen' => 190], $v['buyer_email'] ?? '', $errors['buyer_email'] ?? null) ?>
        <?= field('recipient_name', ['label' => 'For', 'maxlen' => 150], $v['recipient_name'] ?? '') ?>
        <?= field('recipient_email', ['label' => 'Recipient email', 'type' => 'email', 'maxlen' => 190], $v['recipient_email'] ?? '', $errors['recipient_email'] ?? null) ?>
      </div>
      <?= field('message', ['label' => 'Message on the voucher', 'type' => 'textarea', 'rows' => 3, 'maxlen' => 500], $v['message'] ?? '') ?>
      <div class="field check"><label><input type="checkbox" name="send" value="1"<?= !is_post() || !empty($v['send']) ? ' checked' : '' ?>> Email the voucher to the recipient (or the buyer if there is no recipient email)</label></div>
      <div class="form-actions"><button class="btn pri" type="submit">Create voucher</button></div>
    </form>
    <?php layout_end();
    return;
}

if ($id !== null) {
    $voucher = scoped_find('gift_vouchers', (int)$id) ?? abort(404);
    if (is_post()) {
        $do = post('do');
        if ($do === 'send' && ($to = send_gift_voucher($p, $voucher))) flash('Voucher emailed to ' . $to . '.');
        elseif ($do === 'send') flash('Add a buyer or recipient email first.', 'err');
        if ($do === 'cancel' && $voucher['status'] === 'active' && can('bookings.override')) {
            scoped_update('gift_vouchers', (int)$voucher['id'], ['status' => 'cancelled', 'updated_at' => now()]);
            log_activity('voucher.cancelled', ['property_id' => $pid, 'entity_type' => 'gift_voucher', 'entity_id' => (int)$voucher['id'], 'meta' => ['code' => $voucher['code'], 'balance' => $voucher['balance']]]);
            flash('Voucher cancelled. Give back any money yourself if needed.');
        }
        redirect('/dashboard/vouchers/' . (int)$voucher['id']);
    }
    $uses = rows('SELECT u.*, b.reference FROM gift_voucher_uses u JOIN bookings b ON b.id = u.booking_id AND b.property_id = u.property_id WHERE u.property_id = ? AND u.voucher_id = ? ORDER BY u.id', [$pid, $voucher['id']]);
    $problem = voucher_problem($p, $voucher);
    layout_start('Voucher ' . $voucher['code'], ['zone' => 'dashboard', 'active' => '/dashboard/vouchers']);
    page_head('Voucher ' . $voucher['code'], $problem && to_cents($voucher['balance']) > 0 ? $problem : 'Use it from a booking: open the booking and enter the code under Payments.', '<a class="btn ghost" href="/dashboard/vouchers">All vouchers</a>');
    ?>
    <section class="card">
      <dl class="facts">
        <div><dt>Value</dt><dd><?= h(money($voucher['amount'], $voucher['currency'])) ?></dd></div>
        <div><dt>Left</dt><dd><b><?= h(money($voucher['balance'], $voucher['currency'])) ?></b></dd></div>
        <div><dt>Valid until</dt><dd><?= $voucher['expires_on'] ? h(nice_date($voucher['expires_on'])) : 'No end date' ?></dd></div>
        <div><dt>Paid by</dt><dd><?= h(VOUCHER_PAID_BY[$voucher['paid_by']] ?? $voucher['paid_by']) ?> · <?= h(nice_date(substr($voucher['created_at'], 0, 10))) ?></dd></div>
        <div><dt>Bought by</dt><dd><?= h((string)$voucher['buyer_name']) ?><br><span class="muted small"><?= h((string)$voucher['buyer_email']) ?></span></dd></div>
        <div><dt>For</dt><dd><?= h((string)$voucher['recipient_name']) ?><br><span class="muted small"><?= h((string)$voucher['recipient_email']) ?></span></dd></div>
      </dl>
      <?php if ($voucher['message']): ?><p class="small"><b>Message:</b> <?= nl2br(h($voucher['message'])) ?></p><?php endif; ?>
      <?php if ($voucher['status'] === 'active'): ?>
      <form method="post" action="/dashboard/vouchers/<?= (int)$voucher['id'] ?>" class="inline"><?= csrf_field() ?><button class="btn" name="do" value="send" type="submit">Email the voucher</button>
        <?php if (can('bookings.override')): ?> <button class="btn ghost" name="do" value="cancel" type="submit" data-confirm="Cancel this voucher? It can't be used any more.">Cancel voucher</button><?php endif; ?></form>
      <?php else: ?><p><?= badge('Cancelled', 'err') ?></p><?php endif; ?>
    </section>
    <section class="card"><h2>Used on</h2>
      <?php if (!$uses): ?><p class="muted">Not used yet.</p><?php else: ?>
      <div class="table-wrap"><table class="table"><thead><tr><th>Date</th><th>Booking</th><th class="num">Amount</th></tr></thead><tbody>
        <?php foreach ($uses as $u): ?><tr><td><?= h(nice_date(substr($u['created_at'], 0, 10))) ?></td><td><a href="/dashboard/bookings/<?= (int)$u['booking_id'] ?>"><?= h($u['reference']) ?></a></td><td class="num"><?= h(money($u['amount'], $voucher['currency'])) ?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
    </section>
    <?php layout_end();
    return;
}

$list = scoped_rows('gift_vouchers', '1 = 1', [], 'id DESC');
$open = array_filter($list, fn($v) => voucher_problem($p, $v) === null);
layout_start('Gift vouchers', ['zone' => 'dashboard', 'active' => '/dashboard/vouchers']);
page_head('Gift vouchers', 'Sell vouchers for stays and extras. You take the money; guests use the code on a booking.', '<a class="btn pri" href="/dashboard/vouchers/new">Sell a voucher</a>');
?>
<section class="card">
  <p class="muted small"><?= count($open) ?> vouchers can still be used, worth <?= h(money(from_cents(array_sum(array_map(fn($v) => to_cents($v['balance']), $open))), $cur)) ?> in stays still owed.</p>
  <?php if (!$list): ?><p>No vouchers yet.</p><?php else: ?>
  <div class="table-wrap"><table class="table"><thead><tr><th>Code</th><th>For</th><th class="num">Value</th><th class="num">Left</th><th>Valid until</th><th>Status</th></tr></thead><tbody>
  <?php foreach ($list as $v): $prob = voucher_problem($p, $v); ?>
    <tr><td><a href="/dashboard/vouchers/<?= (int)$v['id'] ?>"><?= h($v['code']) ?></a></td><td><?= h((string)($v['recipient_name'] ?: $v['buyer_name'])) ?></td>
      <td class="num"><?= h(money($v['amount'], $v['currency'])) ?></td><td class="num"><?= h(money($v['balance'], $v['currency'])) ?></td>
      <td><?= $v['expires_on'] ? h(nice_date($v['expires_on'])) : '—' ?></td><td><?= $prob ? badge($v['status'] === 'cancelled' ? 'Cancelled' : (to_cents($v['balance']) <= 0 ? 'Used' : 'Expired')) : badge('Active', 'ok') ?></td></tr>
  <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php layout_end();
