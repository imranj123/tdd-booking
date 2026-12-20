<?php
declare(strict_types=1);

// Super admin: bookings where a guest paid but the booking could not be confirmed, plus rejected/charged-back payments.
$list = rows("SELECT b.*, p.name AS property_name, p.phone AS property_phone FROM bookings b JOIN properties p ON p.id = b.property_id
    WHERE b.status = 'payment_conflict' ORDER BY b.updated_at DESC");
$odd = rows("SELECT pay.*, b.reference, p.name AS property_name FROM payments pay JOIN bookings b ON b.id = pay.booking_id AND b.property_id = pay.property_id
    JOIN properties p ON p.id = pay.property_id WHERE pay.status IN ('rejected', 'chargedback') ORDER BY pay.id DESC LIMIT 50");
// Money that is in while its booking is not confirmed: should always be empty (cron finishes interrupted payments within minutes).
$stuck = rows("SELECT pay.*, b.reference, b.status AS booking_status, p.name AS property_name FROM payments pay JOIN bookings b ON b.id = pay.booking_id AND b.property_id = pay.property_id
    JOIN properties p ON p.id = pay.property_id WHERE pay.applied = 0 OR (pay.status = 'success' AND pay.provider <> 'manual' AND b.status IN ('pending', 'expired')) ORDER BY pay.id DESC LIMIT 50");

layout_start('Payment conflicts', ['zone' => 'admin']);
page_head('Payment conflicts', count($list) . ' open', '<a class="btn ghost" href="/admin/bookings">All bookings</a>');
?>
<?php if ($stuck): ?>
<section class="card"><h2>Paid but not confirmed</h2>
  <p class="muted small">These finish by themselves within about 10 minutes. If one stays here, check that the 5-minute job is running and contact the property.</p>
  <table class="table"><thead><tr><th>When</th><th>Booking</th><th>Property</th><th>Booking status</th><th class="num">Amount</th></tr></thead><tbody>
  <?php foreach ($stuck as $x): ?><tr><td class="small"><?= h(nice_datetime($x['created_at'])) ?></td><td><?= h($x['reference']) ?></td><td><?= h($x['property_name']) ?></td><td><?= badge(BOOKING_STATUS_LABELS[$x['booking_status']] ?? $x['booking_status'], 'err') ?></td><td class="num"><?= h(money($x['amount'], $x['currency'])) ?></td></tr><?php endforeach; ?>
  </tbody></table></section>
<?php endif; ?>
<?php if (!$list): ?><div class="card empty"><p>No open payment conflicts.</p></div><?php else: ?>
<div class="table-wrap card"><table class="table">
  <thead><tr><th>Reference</th><th>Property</th><th>Guest</th><th>Stay</th><th class="num">Paid</th><th>Since</th></tr></thead>
  <tbody><?php foreach ($list as $b): ?>
    <tr><td><b><?= h($b['reference']) ?></b></td><td><a href="/admin/properties/<?= (int)$b['property_id'] ?>"><?= h($b['property_name']) ?></a><br><small class="muted"><?= h($b['property_phone']) ?></small></td>
      <td><?= h($b['guest_name']) ?><br><small class="muted"><?= h($b['guest_email']) ?> · <?= h($b['guest_phone']) ?></small></td>
      <td class="nowrap"><?= h(nice_date($b['check_in'])) ?> → <?= h(nice_date($b['check_out'])) ?></td>
      <td class="num"><?= h(money($b['amount_paid'], $b['currency'])) ?></td><td class="small"><?= h(nice_datetime($b['updated_at'])) ?></td></tr>
  <?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>
<section class="card"><h2>Rejected and charged-back payments</h2>
<?php if (!$odd): ?><p class="muted">None.</p><?php else: ?>
  <table class="table"><thead><tr><th>When</th><th>Booking</th><th>Property</th><th>Status</th><th class="num">Amount</th></tr></thead><tbody>
  <?php foreach ($odd as $x): ?><tr><td class="small"><?= h(nice_datetime($x['created_at'])) ?></td><td><?= h($x['reference']) ?></td><td><?= h($x['property_name']) ?></td><td><?= badge(ucfirst($x['status']), 'err') ?></td><td class="num"><?= h(money($x['amount'], $x['currency'])) ?></td></tr><?php endforeach; ?>
  </tbody></table>
<?php endif; ?></section>
<?php layout_end();
