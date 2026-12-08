<?php
declare(strict_types=1);

$p = current_property();
$enabledGateways = enabled_gateway_names(property_gateways());
$roomTypes = scoped_count('room_types');
$units = scoped_count('units');
$team = scoped_count('property_users');
$domain = scoped_rows('property_domains', 'verified_at IS NOT NULL', [], 'is_primary DESC')[0] ?? null;
$bookingUrl = $domain ? 'https://' . $domain['domain'] : app_url('/' . $p['slug']);

$steps = [
    ['Add contact details', $p['email'] && $p['phone'], '/dashboard/settings', 'settings.edit'],
    ['Set taxes, deposit and cancellation policy', $p['cancellation_policy'] !== null && $p['cancellation_policy'] !== '', '/dashboard/settings/policies', 'settings.edit'],
    ['Upload your logo and colours', (bool)$p['logo_path'], '/dashboard/settings/branding', 'settings.edit'],
    ['Switch on a payment method', (bool)$enabledGateways, '/dashboard/settings/payments', 'payments.edit'],
    ['Invite your team', $team > 1, '/dashboard/team', 'team.manage'],
];
$done = count(array_filter($steps, fn($s) => $s[1]));

layout_start('Overview', ['zone' => 'dashboard']);
$first = ($n = current_user()['name']) ? explode(' ', $n)[0] : '';
$arrivals = (int)val("SELECT COUNT(*) FROM bookings WHERE property_id = ? AND check_in = ? AND status IN ('confirmed', 'pending')", [tenant_id(), property_today($p)]);
?>
<section class="hero-card">
  <span class="pill live-dot"><?= h($p['name']) ?></span>
  <h1><?= h($first ? "Welcome back, $first" : 'Welcome back') ?></h1>
  <p><?= $arrivals ? h("$arrivals arrival" . ($arrivals === 1 ? '' : 's') . ' today.') . ' ' : '' ?>Rooms, rates and your calendar in one place. Your booking page is <?= $p['status'] === 'active' ? 'live' : 'not public yet' ?>.</p>
  <div class="hero-actions">
    <a class="btn pri" href="/dashboard/calendar">Open calendar</a>
    <a class="btn" href="/dashboard/rates">Rates</a>
    <?php if ($p['status'] === 'active'): ?><a class="btn accent" href="<?= h($bookingUrl) ?>" target="_blank" rel="noopener">View booking page ↗</a><?php endif; ?>
  </div>
</section>
<div class="stats">
  <div class="stat card"><span class="stat-n">—</span><span class="stat-l">Bookings this month</span><small class="muted">Coming soon</small></div>
  <div class="stat card"><span class="stat-n"><?= $roomTypes ?></span><span class="stat-l">Room types</span></div>
  <div class="stat card"><span class="stat-n"><?= $units ?></span><span class="stat-l">Rooms / units</span></div>
  <div class="stat card"><span class="stat-n"><?= $team ?></span><span class="stat-l">Team members</span></div>
</div>

<div class="grid-main">
  <section class="card">
    <div class="card-head"><h2>Get ready for bookings</h2><span class="badge <?= $done === count($steps) ? 'ok' : '' ?>"><?= $done ?> of <?= count($steps) ?></span></div>
    <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="<?= count($steps) ?>" aria-valuenow="<?= $done ?>"><span style="width:<?= (int)round($done / count($steps) * 100) ?>%"></span></div>
    <ul class="checklist">
      <?php foreach ($steps as [$label, $ok, $href, $perm]): ?>
        <li class="<?= $ok ? 'done' : '' ?>"><span class="tick" aria-hidden="true"><?= $ok ? '✓' : '' ?></span>
          <?php if (!$ok && can($perm)): ?><a href="<?= h($href) ?>"><?= h($label) ?></a><?php else: ?><span><?= h($label) ?></span><?php endif; ?>
          <span class="sr-only"><?= $ok ? '(done)' : '(to do)' ?></span></li>
      <?php endforeach; ?>
    </ul>
  </section>

  <section class="card">
    <h2>Your property</h2>
    <dl class="facts">
      <div><dt>Booking page</dt><dd><?php if ($p['status'] === 'active'): ?><a href="<?= h($bookingUrl) ?>" target="_blank" rel="noopener"><?= h(preg_replace('#^https?://#', '', $bookingUrl)) ?></a><?php else: ?><span class="muted">Not live yet</span><?php endif; ?></dd></div>
      <div><dt>Check-in / out</dt><dd><?= h(substr($p['check_in_time'], 0, 5)) ?> / <?= h(substr($p['check_out_time'], 0, 5)) ?></dd></div>
      <div><dt>Taxes</dt><dd>VAT <?= pct($p['vat_percent']) ?> · Service <?= pct($p['service_charge_percent']) ?></dd></div>
      <div><dt>At booking</dt><dd><?= h(deposit_summary($p)) ?></dd></div>
      <div><dt>Payments</dt><dd><?= $enabledGateways ? h(implode(', ', $enabledGateways)) : badge('None switched on') ?></dd></div>
    </dl>
  </section>
</div>
<?php layout_end();
