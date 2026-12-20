<?php
declare(strict_types=1);

// Turn an imported OTA block into a confirmed booking (source OTA + channel) so it counts in occupancy and revenue.
$pid = tenant_id();
$p = current_property();
$ev = row('SELECT e.*, c.channel, u.name AS unit_name FROM external_events e JOIN calendar_connections c ON c.id = e.connection_id AND c.property_id = e.property_id
    JOIN units u ON u.id = e.unit_id AND u.property_id = e.property_id WHERE e.id = ? AND e.property_id = ?', [(int)$params['event'], $pid]);
if (!$ev) throw new Halt(404, 'Not found');
if ($ev['booking_id']) redirect('/dashboard/bookings/' . (int)$ev['booking_id']);
$error = null;
if (is_post()) {
    [$b, $error] = ical_convert_event($pid, (int)$ev['id'], post('guest_name'), post('total'), (int)post('adults', '2'), (int)post('children', '0'), (int)current_user()['id']);
    if ($b) { flash('Booking ' . $b['reference'] . ' created from ' . ical_channel_label($ev['channel']) . '.'); redirect('/dashboard/bookings/' . (int)$b['id']); }
}
layout_start('Make booking from OTA', ['zone' => 'dashboard', 'active' => '/dashboard/channels']);
page_head('Make a booking from ' . ical_channel_label($ev['channel']), $ev['unit_name'] . ' · ' . nice_date($ev['start_date']) . ' → ' . nice_date($ev['end_date']), '<a class="btn ghost" href="/dashboard/channels">Channels</a>');
?>
<?php if ($error): ?><div class="flash err" role="alert"><?= h($error) ?></div><?php endif; ?>
<form method="post" class="card form">
  <?= csrf_field() ?>
  <p class="muted">The guest paid <?= h(ical_channel_label($ev['channel'])) ?>, so the booking is saved as paid. iCal doesn't send names or prices: copy them from the OTA.
    OTA bookings are not charged <?= BRAND ?> commission.</p>
  <label>Guest name <input type="text" name="guest_name" maxlength="150" required value="<?= h(post('guest_name')) ?>"></label>
  <div class="grid-2">
    <label>Adults <input type="number" name="adults" min="1" max="50" value="<?= h(post('adults', '2')) ?>"></label>
    <label>Children <input type="number" name="children" min="0" max="50" value="<?= h(post('children', '0')) ?>"></label>
  </div>
  <label>Total price (<?= h($p['currency']) ?>) <input type="text" name="total" inputmode="decimal" required placeholder="45000.00" value="<?= h(post('total')) ?>"></label>
  <button class="btn primary" type="submit">Create booking</button>
</form>
<?php layout_end();
