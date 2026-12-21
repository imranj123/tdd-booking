<?php
declare(strict_types=1);

// Today (feature owner_app): the phone app's first screen. One property, one day, quick actions.
$p = current_property();
$today = property_today($p);
$d = owner_today($p, $today);
$money = can('reports.view');
$tel = fn(?string $x) => $x ? '<a class="btn ghost small" href="tel:' . h(preg_replace('/[^\d+]/', '', $x)) . '">Call</a>' : '';
layout_start('Today', ['zone' => 'dashboard', 'active' => '/dashboard/today']);
page_head('Today', h(date('l j F', strtotime($today))) . ' · ' . h($p['name']));
?>
<div class="today-stats">
  <a class="card" href="/dashboard/bookings?tab=arrivals"><b><?= count($d['arrivals']) ?></b><span>Arriving</span></a>
  <a class="card" href="/dashboard/bookings?tab=departures"><b><?= count($d['departures']) ?></b><span>Leaving</span></a>
  <div class="card"><b><?= $d['in_house'] ?></b><span>Staying on</span></div>
  <a class="card<?= $d['waiting'] ? ' attn' : '' ?>" href="/dashboard/bookings?tab=attention"><b><?= $d['waiting'] ?></b><span>To approve</span></a>
  <?php if ($d['slips']): ?><a class="card attn" href="/dashboard/bookings"><b><?= $d['slips'] ?></b><span>Bank slips to check</span></a><?php endif; ?>
  <div class="card"><b><?= $d['new_today'] ?></b><span>New bookings today</span></div>
</div>

<section class="card"><h2>Arriving</h2>
<?php if (!$d['arrivals']): ?><p class="muted">No arrivals today.</p><?php else: ?><ul class="today-list">
  <?php foreach ($d['arrivals'] as $b): $left = to_cents($b['total']) - to_cents($b['amount_paid']); ?>
  <li><div><a href="/dashboard/bookings/<?= (int)$b['id'] ?>"><b><?= h($b['guest_name']) ?></b></a> <?= $b['status'] === 'checked_in' ? badge('Checked in', 'ok') : '' ?>
    <br><small class="muted"><?= h($b['reference']) ?> · <?= (int)$b['nights'] ?> nights · <?= (int)$b['adults'] + (int)$b['children'] ?> guests<?= $money && $left > 0 ? ' · ' . h(money(from_cents($left), $b['currency'])) . ' to pay' : '' ?></small></div>
    <div class="today-actions"><?= $tel($b['guest_phone']) ?><?php if ($b['status'] === 'confirmed'): ?><form method="post" action="/dashboard/bookings/<?= (int)$b['id'] ?>" class="inline"><?= csrf_field() ?><button class="btn pri small" name="do" value="check_in" type="submit">Check in</button></form><?php endif; ?></div></li>
  <?php endforeach; ?></ul><?php endif; ?>
</section>

<section class="card"><h2>Leaving</h2>
<?php if (!$d['departures']): ?><p class="muted">No departures today.</p><?php else: ?><ul class="today-list">
  <?php foreach ($d['departures'] as $b): $left = to_cents($b['total']) - to_cents($b['amount_paid']); ?>
  <li><div><a href="/dashboard/bookings/<?= (int)$b['id'] ?>"><b><?= h($b['guest_name']) ?></b></a> <?= $b['status'] === 'checked_out' ? badge('Checked out', 'ok') : '' ?>
    <br><small class="muted"><?= h($b['reference']) ?><?= $money && $left > 0 ? ' · ' . h(money(from_cents($left), $b['currency'])) . ' still to pay' : '' ?></small></div>
    <div class="today-actions"><?= $tel($b['guest_phone']) ?><?php if ($b['status'] === 'checked_in'): ?><form method="post" action="/dashboard/bookings/<?= (int)$b['id'] ?>" class="inline"><?= csrf_field() ?><button class="btn small" name="do" value="check_out" type="submit">Check out</button></form><?php endif; ?></div></li>
  <?php endforeach; ?></ul><?php endif; ?>
</section>

<?php if ($d['extras']): ?>
<section class="card"><h2>Extras today</h2><ul class="today-list">
  <?php foreach ($d['extras'] as $x): ?><li><div><b><?= h($x['name']) ?></b><?= (int)$x['quantity'] > 1 ? ' × ' . (int)$x['quantity'] : '' ?><br><small class="muted"><a href="/dashboard/bookings/<?= (int)$x['bid'] ?>"><?= h($x['reference']) ?></a> · <?= h($x['guest_name']) ?></small></div></li><?php endforeach; ?>
</ul></section>
<?php endif; ?>
<p class="muted small">Add this to your home screen: in Chrome tap ⋮ → "Add to Home screen"; on iPhone, in Safari tap Share → "Add to Home Screen".</p>
<?php layout_end();
