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
$guide = $p['status'] === 'draft' && can('settings.edit') && feature_on('setup_guide', tenant_id()) ? onboarding_steps($p) : null;
// Until setup is finished, signing in opens the guide first, like an installer. "Go to the dashboard for now" skips it until the next sign-in.
if ($guide && !$p['golive_requested_at'] && onboarding_missing($guide) && empty($_SESSION['setup_later'][tenant_id()])) redirect('/dashboard/setup');

layout_start('Overview', ['zone' => 'dashboard']);
$first = ($n = current_user()['name']) ? explode(' ', $n)[0] : '';
$today = property_today($p);
$arrivals = (int)val("SELECT COUNT(*) FROM bookings WHERE property_id = ? AND check_in = ? AND status = 'confirmed'", [tenant_id(), $today]);
$monthStart = substr($today, 0, 8) . '01';
$month = row("SELECT COUNT(*) AS n, COALESCE(SUM(total), 0) AS value FROM bookings WHERE property_id = ? AND created_at >= ? AND status IN ('confirmed', 'checked_in', 'checked_out')", [tenant_id(), $monthStart]);
$inHouse = (int)val("SELECT COUNT(*) FROM bookings WHERE property_id = ? AND status = 'checked_in'", [tenant_id()]);
$icalConflicts = (int)val("SELECT COUNT(*) FROM ical_conflicts WHERE property_id = ? AND status = 'open'", [tenant_id()]);
$icalErrors = (int)val("SELECT COUNT(*) FROM calendar_connections WHERE property_id = ? AND is_active = 1 AND last_import_status = 'error'", [tenant_id()]);
$attention = (int)val("SELECT COUNT(*) FROM bookings WHERE property_id = ? AND (status = 'payment_conflict' OR (status = 'pending' AND awaiting_approval = 1))", [tenant_id()]);
?>
<?php if ($icalConflicts): ?><div class="flash err" role="alert"><strong>Possible double booking.</strong> <?= $icalConflicts ?> OTA calendar conflict<?= $icalConflicts === 1 ? '' : 's' ?> with your bookings. <a href="/dashboard/channels">Review now</a></div><?php endif; ?>
<?php if ($icalErrors): ?><div class="flash warn" role="status"><?= $icalErrors ?> channel calendar<?= $icalErrors === 1 ? ' is' : 's are' ?> not syncing. <a href="/dashboard/channels">Check channels</a></div><?php endif; ?>
<section class="hero-card">
  <span class="pill live-dot"><?= h($p['name']) ?></span>
  <h1><?= h($first ? "Welcome back, $first" : 'Welcome back') ?></h1>
  <p><?= $arrivals ? h("$arrivals arrival" . ($arrivals === 1 ? '' : 's') . ' today.') . ' ' : '' ?>Rooms, rates and your calendar in one place. Your booking page is <?= $p['status'] === 'active' ? 'live' : 'not public yet' ?>.</p>
  <div class="hero-actions">
    <a class="btn pri" href="/dashboard/bookings">Bookings</a>
    <a class="btn" href="/dashboard/calendar">Calendar</a>
    <a class="btn" href="/dashboard/rates">Rates</a>
    <?php if ($p['status'] === 'active'): ?><a class="btn accent" href="<?= h($bookingUrl) ?>" target="_blank" rel="noopener">View booking page ↗</a><?php endif; ?>
  </div>
</section>
<div class="stats">
  <a class="stat card" href="/dashboard/bookings?tab=all&amp;sort=created"><span class="stat-n"><?= (int)$month['n'] ?></span><span class="stat-l">Bookings this month</span><small class="muted"><?= h(money($month['value'], $p['currency'])) ?></small></a>
  <a class="stat card" href="/dashboard/bookings?tab=arrivals"><span class="stat-n"><?= $arrivals ?></span><span class="stat-l">Arrivals today</span></a>
  <a class="stat card" href="/dashboard/bookings?tab=in_house"><span class="stat-n"><?= $inHouse ?></span><span class="stat-l">In house</span></a>
  <a class="stat card" href="/dashboard/bookings?tab=attention"><span class="stat-n"><?= $attention ?></span><span class="stat-l">Needs action</span><?= $attention ? '<small>' . badge('Approve or resolve', 'warn') . '</small>' : '' ?></a>
</div>

<div class="grid-main">
  <?php if ($guide): $left = count(onboarding_missing($guide)); ?>
  <section class="card"><h2>Setup guide</h2>
    <p><?= $left ? h($left . ' step' . ($left === 1 ? '' : 's') . ' left before your booking page can go live.') : ($p['golive_requested_at'] ? 'You asked to go live. We will check your page and switch it on.' : 'Everything needed is done. You can ask to go live.') ?></p>
    <a class="btn pri" href="/dashboard/setup"><?= $left ? 'Continue setup' : 'Open the guide' ?></a></section>
  <?php else: ?>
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
  <?php endif; ?>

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
