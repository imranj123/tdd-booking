<?php
declare(strict_types=1);

$id = (int)$params['id'];
$p = row('SELECT p.*, pl.name AS plan_name, pl.billing_type, pl.monthly_fee_lkr, pl.commission_percent
          FROM properties p LEFT JOIN plans pl ON pl.id = p.plan_id WHERE p.id = ?', [$id]);
if (!$p) abort(404);

$domains = rows('SELECT * FROM property_domains WHERE property_id = ? ORDER BY is_primary DESC, domain', [$id]);
$members = rows('SELECT pu.id AS membership_id, pu.role, pu.created_at AS joined_at, u.id, u.name, u.email, u.password_hash IS NOT NULL AS has_password, u.last_login_at
                 FROM property_users pu JOIN users u ON u.id = pu.user_id WHERE pu.property_id = ? ORDER BY FIELD(pu.role, \'owner\', \'manager\', \'front_desk\'), u.name', [$id]);
$gws = rows('SELECT provider, mode, is_enabled FROM property_payment_gateways WHERE property_id = ? ORDER BY sort_order', [$id]);
$counts = [
    'Room types' => (int)val('SELECT COUNT(*) FROM room_types WHERE property_id = ?', [$id]),
    'Units' => (int)val('SELECT COUNT(*) FROM units WHERE property_id = ?', [$id]),
    'Bookings' => (int)val('SELECT COUNT(*) FROM bookings WHERE property_id = ?', [$id]),
];
$activity = rows('SELECT a.*, u.name AS user_name FROM activity_logs a LEFT JOIN users u ON u.id = a.user_id WHERE a.property_id = ? ORDER BY a.id DESC LIMIT 8', [$id]);
$features = array_filter(array_keys(FEATURES), fn($f) => feature_on($f, $id));
$publicUrl = app_url('/' . $p['slug']);
$missing = $p['status'] === 'draft' ? onboarding_missing(onboarding_steps($p)) : [];

layout_start($p['name'], ['zone' => 'admin', 'active' => '/admin/properties']);
page_head($p['name'], PROPERTY_TYPES[$p['type']] . ' · ' . trim($p['city'] . ', ' . $p['district'], ', '),
    '<a class="btn" href="/admin/properties/' . $id . '/edit">Edit details</a>'
    . '<form method="post" action="/admin/properties/' . $id . '/open" class="inline">' . csrf_field() . '<button class="btn pri" type="submit">Open dashboard</button></form>');
?>
<?php if ($p['status'] === 'draft'): ?>
<section class="card"><div class="card-head"><h2>Go live</h2><?= $p['golive_requested_at'] ? badge('Asked ' . nice_date($p['golive_requested_at']), 'warn') : '' ?></div>
  <p><?= $missing ? 'Still to do: ' . h(implode(', ', $missing)) . '.' : 'Every needed setup step is done.' ?></p>
  <p class="muted small">Going live makes the booking page public and cancels its test bookings. <?php foreach ($gws as $g): if ($g['is_enabled'] && $g['mode'] === 'sandbox' && empty(PAYMENT_GATEWAYS[$g['provider']]['manual'])): ?><b><?= h(PAYMENT_GATEWAYS[$g['provider']]['name'] ?? $g['provider']) ?> is still in test mode.</b> <?php endif; endforeach; ?></p>
  <form method="post" action="/admin/properties/<?= $id ?>/go-live" class="inline" data-confirm="Make this booking page public?"><?= csrf_field() ?><button class="btn pri" type="submit">Go live</button></form>
  <a class="btn" href="/<?= h($p['slug']) ?>" target="_blank" rel="noopener">Preview ↗</a></section>
<?php endif; ?>
<div class="grid-main">
  <div class="stack">
    <section class="card">
      <div class="card-head"><h2>Overview</h2><?= status_badge($p['status']) ?></div>
      <dl class="facts">
        <div><dt>Booking page</dt><dd><?php if ($p['status'] === 'active'): ?><a href="<?= h($publicUrl) ?>" target="_blank" rel="noopener"><?= h($publicUrl) ?></a><?php else: ?><span class="muted"><?= h($publicUrl) ?> (live when active)</span><?php endif; ?></dd></div>
        <div><dt>Plan</dt><dd><?= $p['plan_name'] ? h($p['plan_name']) . ' <span class="muted">· ' . h(plan_summary($p)) . '</span>' : '<span class="muted">No plan yet</span>' ?></dd></div>
        <div><dt>Contact</dt><dd><?= h(implode(' · ', array_filter([$p['email'], $p['phone']]))) ?: '<span class="muted">—</span>' ?></dd></div>
        <div><dt>Check-in / out</dt><dd><?= h(substr($p['check_in_time'], 0, 5)) ?> / <?= h(substr($p['check_out_time'], 0, 5)) ?></dd></div>
        <div><dt>Taxes</dt><dd>VAT <?= pct($p['vat_percent']) ?> · Service <?= pct($p['service_charge_percent']) ?></dd></div>
        <div><dt>Deposit</dt><dd><?= h(deposit_summary($p)) ?></dd></div>
        <div><dt>Payments</dt><dd><?php if (!$gws): ?><span class="muted">Not set up</span><?php else: foreach ($gws as $g): ?><?= badge((PAYMENT_GATEWAYS[$g['provider']]['name'] ?? $g['provider']) . ($g['is_enabled'] ? ($g['mode'] === 'sandbox' && (PAYMENT_GATEWAYS[$g['provider']]['modes'] ?? false) ? ' · test' : ' · on') : ' · off'), $g['is_enabled'] ? 'ok' : '') ?> <?php endforeach; endif; ?></dd></div>
        <div><dt>New features</dt><dd><?= $features ? h(implode(', ', array_map(fn($f) => FEATURES[$f]['name'], $features))) : '<span class="muted">None</span>' ?> <a class="small" href="/admin/features">Change</a></dd></div>
        <?php foreach ($counts as $k => $n): ?><div><dt><?= h($k) ?></dt><dd><?= $n ?></dd></div><?php endforeach; ?>
      </dl>
    </section>

    <section class="card">
      <div class="card-head"><h2>Team</h2></div>
      <?php if (!$members): ?><p class="muted">No users yet. Add the owner below.</p><?php else: ?>
      <ul class="people">
        <?php foreach ($members as $m): ?>
          <li><span class="avatar"><?= h(mb_strtoupper(mb_substr($m['name'], 0, 1))) ?></span>
            <div><b><?= h($m['name']) ?></b> <span class="muted small"><?= h($m['email']) ?></span><br>
            <small><?= h(ROLE_LABELS[$m['role']]) ?> · <?= $m['has_password'] ? ($m['last_login_at'] ? 'last in ' . h(nice_datetime($m['last_login_at'])) : 'never signed in') : 'invite not accepted' ?></small></div></li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
      <details class="add-box" <?= $members ? '' : 'open' ?>>
        <summary>Add owner</summary>
        <form method="post" action="/admin/properties/<?= $id ?>/owner" class="form">
          <?= csrf_field() ?>
          <div class="grid-2">
            <div class="field"><label for="o_name">Name</label><input id="o_name" name="name" required maxlength="120"></div>
            <div class="field"><label for="o_email">Email</label><input id="o_email" name="email" type="email" required></div>
          </div>
          <p class="muted small">New users get an email to set their password (link valid 7 days). Existing users are added straight away.</p>
          <button class="btn pri" type="submit">Add owner & send invite</button>
        </form>
      </details>
    </section>
  </div>

  <div class="stack">
    <section class="card">
      <div class="card-head"><h2>Custom domains</h2><a class="small" href="/admin/domains?property_id=<?= $id ?>">Manage</a></div>
      <?php if (!$domains): ?><p class="muted small">None. Guests use <?= h($publicUrl) ?>.</p><?php else: ?>
      <ul class="plain">
        <?php foreach ($domains as $d): ?>
          <li><b><?= h($d['domain']) ?></b> <?= $d['is_primary'] ? badge('Primary') : '' ?><br>
          <?= $d['verified_at'] ? badge('Verified', 'ok') : badge('Not verified', 'warn') ?> <?= badge('SSL ' . $d['ssl_status'], $d['ssl_status'] === 'active' ? 'ok' : ($d['ssl_status'] === 'failed' ? 'err' : 'warn')) ?></li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
      <form method="post" action="/admin/domains" class="form inline-form">
        <?= csrf_field() ?><input type="hidden" name="do" value="add"><input type="hidden" name="property_id" value="<?= $id ?>"><input type="hidden" name="return" value="/admin/properties/<?= $id ?>">
        <label class="sr-only" for="d_new">Domain</label><input id="d_new" name="domain" placeholder="book.clientsite.com" required>
        <button class="btn" type="submit">Add</button>
      </form>
    </section>

    <section class="card">
      <div class="card-head"><h2>Recent activity</h2><a class="small" href="/admin/activity?property_id=<?= $id ?>">All</a></div>
      <?php if (!$activity): ?><p class="muted small">Nothing yet.</p><?php else: ?>
      <ul class="feed">
        <?php foreach ($activity as $a): ?><li><b><?= h($a['action']) ?></b><br><span class="muted small"><?= h($a['user_name'] ?? 'system') ?> · <?= h(nice_datetime($a['created_at'])) ?></span></li><?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </section>
  </div>
</div>
<?php $why = delete_property_problem($p); ?>
<section class="card danger-zone"><h2>Delete property</h2>
<?php if ($why): ?><p class="muted"><?= h($why) ?></p>
<?php else: ?><p>Removes the property, its rooms, rates, photos, test bookings and settings for good. Its team keeps their logins. This can't be undone.</p>
  <form method="post" action="/admin/properties/<?= $id ?>/delete" class="form" data-confirm="Delete <?= h($p['name']) ?> for good?"><?= csrf_field() ?>
    <?= field('confirm', ['label' => 'Type ' . $p['slug'] . ' to confirm', 'required' => true, 'maxlen' => 120], '') ?>
    <button class="btn danger" type="submit">Delete for good</button></form>
<?php endif; ?></section>
<?php layout_end();
