<?php
declare(strict_types=1);

// Change a booking's dates, guests or rooms (bookings.manage; an agreed price needs bookings.override).
$pid = tenant_id();
$p = current_property();
$b = scoped_find('bookings', (int)$params['id']);
if (!$b) abort(404);
$back = '/dashboard/bookings/' . (int)$b['id'];
$self = $back . '/change';
$problem = booking_change_problem($b);
$types = scoped_rows('room_types', 'is_active = 1', [], 'sort_order, id');
$v = ['check_in' => $b['check_in'], 'check_out' => $b['check_out'], 'adults' => (string)$b['adults'], 'children' => (string)$b['children'], 'qty' => booking_selection($b), 'total' => '', 'reason' => '', 'notify' => '1'];
$errors = [];
$preview = null;
if (is_post() && !$problem) {
    $v = array_intersect_key($_POST, $v) + ['notify' => ''] + $v;
    [$stay, $errors] = booking_change_input($p, $b, $v, true);
    $total = trim((string)$v['total']);
    if ($total !== '') {
        if (!can('bookings.override')) $errors['total'] = 'Only owners and managers can set an agreed price.';
        elseif (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $total)) $errors['total'] = 'Enter the agreed total, or leave it empty.';
        elseif (mb_strlen(trim((string)$v['reason'])) < 3) $errors['reason'] = 'Say why the price is different.';
    }
    if (!$errors) {
        if (post('do') === 'save') {
            [$new, $err] = apply_booking_change($p, $b, $stay, ['by' => 'staff', 'user_id' => (int)current_user()['id'], 'total' => $total !== '' ? $total : null,
                'reason' => $total !== '' ? mb_substr(trim((string)$v['reason']), 0, 255) : null, 'notify' => $v['notify'] === '1']);
            if ($new) {
                $over = to_cents($new['amount_paid']) - to_cents($new['total']);
                flash('Booking changed.' . ($over > 0 ? ' The guest has paid ' . money(from_cents($over), $new['currency']) . ' more than the new total. Refund it yourself, then record the refund.' : ''));
                redirect($back);
            }
            $errors['check_in'] = $err;
        } else {
            [$preview, $err] = booking_change_preview($p, $b, $stay, true);
            if (!$preview) $errors['check_in'] = $err;
        }
    }
}
layout_start('Change ' . $b['reference'], ['zone' => 'dashboard', 'active' => '/dashboard/bookings']);
page_head('Change ' . $b['reference'], $b['guest_name'] . ' · now ' . nice_date($b['check_in']) . ' → ' . nice_date($b['check_out']) . ' · ' . money($b['total'], $b['currency']), '<a class="btn ghost" href="' . h($back) . '">Back to the booking</a>');
if ($problem): ?><div class="card"><p><?= h($problem) ?></p></div><?php layout_end(); return; endif;
if ($errors) echo '<div class="flash err" role="alert">' . h(implode(' ', array_unique($errors))) . '</div>';
?>
<form method="post" action="<?= h($self) ?>" class="card form"><?= csrf_field() ?>
  <p class="muted small">The current nights stay held until the new ones are secured. If they can't all be secured, nothing changes.</p>
  <div class="grid-2">
    <?= field('check_in', ['label' => 'Check-in', 'type' => 'date', 'required' => true], $v['check_in']) ?>
    <?= field('check_out', ['label' => 'Check-out', 'type' => 'date', 'required' => true], $v['check_out']) ?>
    <?= field('adults', ['label' => 'Adults', 'type' => 'int', 'required' => true], $v['adults']) ?>
    <?= field('children', ['label' => 'Children', 'type' => 'int'], $v['children']) ?>
  </div>
  <fieldset><legend>Rooms</legend><div class="grid-2"><?php foreach ($types as $t): ?><?= field('qty[' . (int)$t['id'] . ']', ['label' => $t['name'], 'type' => 'int', 'id' => 'qty_' . (int)$t['id']], (string)($v['qty'][$t['id']] ?? '')) ?><?php endforeach; ?></div></fieldset>
  <?php if ($preview): $d = to_cents($preview['difference']); ?>
    <div class="flash info"><b>New total: <?= h(money($preview['new_total'], $b['currency'])) ?></b> (<?= $d === 0 ? 'no change' : ($d > 0 ? '+' : '−') . h(money(from_cents(abs($d)), $b['currency'])) ?>).
      Rooms: <?= h(implode(', ', array_map(fn($r) => $r['room_type']['name'] . ' · ' . $r['unit']['name'], $preview['rooms']))) ?>. Add-ons, tax rates and the guest's promotion stay as booked.</div>
  <?php endif; ?>
  <?php if (can('bookings.override')): ?>
  <details class="policy"<?= $v['total'] !== '' ? ' open' : '' ?>><summary>Agree a different price</summary><div class="grid-2">
    <?= field('total', ['label' => 'Agreed total (' . $b['currency'] . ')', 'type' => 'decimal'], $v['total']) ?>
    <?= field('reason', ['label' => 'Reason', 'maxlen' => 255], $v['reason']) ?></div></details>
  <?php endif; ?>
  <?= field('notify', ['label' => 'Email the guest the new details', 'type' => 'checkbox'], $v['notify']) ?>
  <div class="form-actions"><button class="btn" type="submit" name="do" value="preview">Show the new price</button><button class="btn pri" type="submit" name="do" value="save">Save the change</button></div>
</form>
<?php layout_end();
