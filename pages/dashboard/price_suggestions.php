<?php
declare(strict_types=1);

// Rates → Price suggestions (feature price_suggestions). Read only: nothing on this page changes a rate.
$p = current_property();
$rows = price_suggestions($p, property_today($p));
$cur = $p['currency'];
layout_start('Price suggestions', ['zone' => 'dashboard', 'active' => '/dashboard/rates']);
page_head('Price suggestions', 'How full each room type is over the next 8 weeks, with a suggestion where the price could move. Your rates never change by themselves.',
    can('inventory.edit') ? '<a class="btn" href="/dashboard/rates/seasons/new">Add season</a>' : '');
?>
<div class="card">
  <p class="muted small">Counted: bookings, rooms being booked right now and nights blocked by Airbnb or Booking.com (iCal is not real-time, so these can be up to a sync behind).
    Owner blocks and maintenance are left out of the nights you can sell. Suggested: raise about 10% when a week in the next month is <?= (int)(SUGGEST_HIGH * 100) ?>% full or more;
    lower about 10% (or add a last-minute deal) when a week in the next two is <?= (int)(SUGGEST_LOW * 100) ?>% full or less. Whole-property room types are not included.</p>
  <?php if (!$rows): ?><p>No active room types with rooms yet.</p><?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Room type</th><th>Week</th><th class="num">Nights sold</th><th class="num">Full</th><th class="num">Average rate</th><th>Suggestion</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><?= h($r['room_type']['name']) ?></td>
        <td><?= h(date('j M', strtotime($r['from']))) ?> – <?= h(date('j M', strtotime($r['to']))) ?></td>
        <td class="num"><?= (int)$r['sold'] ?> / <?= (int)$r['sellable'] ?></td>
        <td class="num"><?= (int)round($r['occupancy'] * 100) ?>%</td>
        <td class="num"><?= h(money($r['avg_rate'], $cur)) ?></td>
        <td><?php if ($r['action'] === 'raise'): ?><span class="badge ok">Raise to about <?= h(money($r['suggested_rate'], $cur)) ?></span>
          <?php elseif ($r['action'] === 'lower'): ?><span class="badge warn">Lower to about <?= h(money($r['suggested_rate'], $cur)) ?> or add a last-minute deal</span>
          <?php else: ?><span class="muted">Keep</span><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php layout_end();
