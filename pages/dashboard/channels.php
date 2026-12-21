<?php
declare(strict_types=1);

// Channels: per-unit iCal connections with Booking.com, Airbnb and other OTAs (import their calendar, give them ours).
$pid = tenant_id();
$p = current_property();
$edit = can('calendar.edit');
$owner = can('settings.edit');

if (is_post()) {
    $do = post('do');
    if ($do === 'settings') {
        if (!$owner) throw new Halt(403, 'Only owners and managers can change these settings.');
        q('UPDATE properties SET ical_export_other_channels = ?, report_ota_blocks_occupied = ? WHERE id = ?', [post('export_other') ? 1 : 0, post('ota_occupied') ? 1 : 0, $pid]);
        log_activity('ical.settings_changed', ['property_id' => $pid, 'meta' => ['export_other' => (bool)post('export_other'), 'ota_occupied' => (bool)post('ota_occupied')]]);
        stats_rebuild($pid, add_days(date('Y-m-d'), -400), add_days(date('Y-m-d'), ICAL_FUTURE_DAYS));
        flash('Channel settings saved.');
        redirect('/dashboard/channels');
    }
    if ($do === 'add') {
        [$id, $err] = ical_add_connection($pid, (int)post('unit_id'), post('channel'), post('name'), post('import_url'));
        if ($err) { flash($err, 'err'); redirect('/dashboard/channels#add'); }
        $c = ical_connection($pid, $id);
        if ($c['import_url']) {
            $r = ical_sync_connection($c);
            flash($r['ok'] ? "Connected. Read {$r['events']} event" . ($r['events'] === 1 ? '' : 's') . ' from ' . ical_channel_label($c['channel']) . '.' : 'Saved, but the first sync failed: ' . $r['error'], $r['ok'] ? 'ok' : 'err');
        } else {
            flash('Connection added. Copy the export link below into ' . ical_channel_label($c['channel']) . '.');
        }
        redirect('/dashboard/channels');
    }
    $c = ical_connection($pid, (int)post('connection_id'));
    if (!$c) { flash('That connection no longer exists.', 'err'); redirect('/dashboard/channels'); }
    switch ($do) {
        case 'sync':
            $r = ical_sync_connection($c);
            flash($r['ok'] ? "Synced: {$r['events']} event" . ($r['events'] === 1 ? '' : 's') . ($r['conflicts'] ? ", {$r['conflicts']} new conflict" . ($r['conflicts'] === 1 ? '' : 's') : '') . '.' : 'Sync failed: ' . $r['error'], $r['ok'] && !$r['conflicts'] ? 'ok' : 'err');
            break;
        case 'url':
            $err = ical_update_url($c, post('import_url'));
            if ($err) flash($err, 'err');
            else {
                $c = ical_connection($pid, (int)$c['id']);
                $r = $c['import_url'] ? ical_sync_connection($c) : ['ok' => true, 'events' => 0];
                flash($r['ok'] ? 'Calendar link saved.' : 'Saved, but the sync failed: ' . $r['error'], $r['ok'] ? 'ok' : 'err');
            }
            break;
        case 'token':
            ical_regenerate_token($c);
            flash('New export link created. The old link stops working now: paste the new one into ' . ical_channel_label($c['channel']) . '.', 'warn');
            break;
        case 'pause':
        case 'resume':
            ical_set_active($c, $do === 'resume');
            flash($do === 'resume' ? 'Connection resumed.' : 'Connection paused. Its blocks were removed from your calendar.');
            break;
        case 'delete':
            ical_delete_connection($c);
            flash('Connection removed.');
            break;
    }
    redirect('/dashboard/channels');
}

$units = rows('SELECT u.id, u.name, rt.name AS type_name FROM units u JOIN room_types rt ON rt.id = u.room_type_id AND rt.property_id = u.property_id
    WHERE u.property_id = ? AND u.status <> \'inactive\' ORDER BY rt.sort_order, rt.id, CHAR_LENGTH(u.name), u.name', [$pid]);
$unitName = array_column($units, 'name', 'id');
$conns = rows('SELECT c.*, u.name AS unit_name, (SELECT COUNT(*) FROM ical_conflicts x WHERE x.property_id = c.property_id AND x.connection_id = c.id AND x.status = \'open\') AS conflicts
    FROM calendar_connections c JOIN units u ON u.id = c.unit_id AND u.property_id = c.property_id WHERE c.property_id = ? ORDER BY u.name, c.channel, c.id', [$pid]);
$conflicts = rows("SELECT x.*, b.reference, b.guest_name, b.check_in, b.check_out, u.name AS unit_name, c.channel, e.summary
    FROM ical_conflicts x JOIN bookings b ON b.id = x.booking_id AND b.property_id = x.property_id
    JOIN units u ON u.id = x.unit_id AND u.property_id = x.property_id
    JOIN calendar_connections c ON c.id = x.connection_id AND c.property_id = x.property_id
    JOIN external_events e ON e.id = x.external_event_id AND e.property_id = x.property_id
    WHERE x.property_id = ? AND x.status = 'open' ORDER BY x.date_from", [$pid]);
$today = property_today($p);
$events = rows("SELECT e.*, c.channel, u.name AS unit_name, b.reference FROM external_events e
    JOIN calendar_connections c ON c.id = e.connection_id AND c.property_id = e.property_id
    JOIN units u ON u.id = e.unit_id AND u.property_id = e.property_id
    LEFT JOIN bookings b ON b.id = e.booking_id AND b.property_id = e.property_id
    WHERE e.property_id = ? AND e.end_date > ? ORDER BY e.start_date, e.id LIMIT 100", [$pid, $today]);

layout_start('Channels', ['zone' => 'dashboard']);
page_head('Channels', 'Keep Booking.com, Airbnb and other sites in step with your calendar, one room at a time.', feature_on('channel_manager', $pid) ? '<a class="btn ghost" href="/dashboard/channels/manager">Channel manager</a>' : '');
?>
<div class="flash info" role="note"><strong>iCal is not instant.</strong> We read each OTA calendar every 15 minutes, and Booking.com, Airbnb and others read ours every 30 minutes to a few hours.
  A guest could book the same night on two sites inside that gap, so check the conflicts below and keep an eye on last-minute dates. Prices and guest details are never shared.</div>

<?php if ($conflicts): ?>
<section class="card" style="border:2px solid var(--err)" aria-labelledby="conf-h">
  <h2 id="conf-h" style="color:var(--err)">Double-booking alert: <?= count($conflicts) ?> conflict<?= count($conflicts) === 1 ? '' : 's' ?></h2>
  <p class="muted">An OTA shows these nights as taken, but you already have a booking. We did not change your booking. Cancel one of them, or close the dates on the OTA.</p>
  <div class="table-wrap"><table class="table"><thead><tr><th>Room</th><th>OTA</th><th>Nights</th><th>Our booking</th></tr></thead><tbody>
  <?php foreach ($conflicts as $x): ?>
    <tr><td><?= h($x['unit_name']) ?></td><td><?= h(ical_channel_label($x['channel'])) ?><?= $x['summary'] ? '<br><span class="muted small">' . h($x['summary']) . '</span>' : '' ?></td>
      <td class="nowrap"><?= h(nice_date($x['date_from'])) ?> → <?= h(nice_date($x['date_to'])) ?></td>
      <td><a href="/dashboard/bookings/<?= (int)$x['booking_id'] ?>"><?= h($x['reference']) ?></a> · <?= h($x['guest_name']) ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
</section>
<?php endif; ?>

<section class="card" aria-labelledby="st-h">
  <h2 id="st-h">Connections</h2>
  <?php if (!$conns): ?><p class="muted">No channels connected yet. Add one below.</p><?php else: ?>
  <div class="table-wrap"><table class="table"><thead><tr><th>Room · channel</th><th>Last sync</th><th>Events</th><th>Status</th></tr></thead><tbody>
  <?php foreach ($conns as $c): ?>
    <tr>
      <td><strong><?= h($c['unit_name']) ?></strong> · <?= h(ical_channel_label($c['channel'])) ?><?= $c['name'] !== ical_channel_label($c['channel']) ? '<br><span class="muted small">' . h($c['name']) . '</span>' : '' ?></td>
      <td class="nowrap"><?= $c['last_import_at'] ? h(nice_datetime($c['last_import_at'])) : '<span class="muted">Never</span>' ?></td>
      <td><?= (int)$c['events_count'] ?></td>
      <td><?php
        if (!$c['is_active']) echo badge('Paused');
        elseif (!$c['import_url']) echo badge('Export only');
        elseif ($c['last_import_status'] === 'error') echo badge('Error', 'err') . '<br><span class="small" style="color:var(--err)">' . h((string)$c['last_error']) . ((int)$c['fail_count'] > 1 ? ' (' . (int)$c['fail_count'] . ' times)' : '') . '</span>';
        elseif ($c['last_import_status'] === 'ok') echo badge('OK', 'ok');
        else echo badge('Waiting');
        if ((int)$c['conflicts']) echo ' ' . badge((int)$c['conflicts'] . ' conflict' . ((int)$c['conflicts'] === 1 ? '' : 's'), 'err');
      ?></td>
    </tr>
    <tr><td colspan="4" style="border-top:0;padding-top:0">
      <details><summary class="small">Links and actions</summary>
        <div class="form" style="margin-top:10px">
          <label class="small">Export link (paste into <?= h(ical_channel_label($c['channel'])) ?>)</label>
          <div class="copy-row"><input type="text" readonly value="<?= h(ical_export_url($c)) ?>" aria-label="Export link for <?= h($c['unit_name'] . ' ' . ical_channel_label($c['channel'])) ?>"><button type="button" class="btn sm" data-copy>Copy</button></div>
          <?php if ($edit): ?>
          <form method="post" action="/dashboard/channels" class="inline-form" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="do" value="url"><input type="hidden" name="connection_id" value="<?= (int)$c['id'] ?>">
            <label class="small" style="flex:1 1 260px">Import link from <?= h(ical_channel_label($c['channel'])) ?> <input type="url" name="import_url" placeholder="<?= $c['import_url'] ? 'Saved (hidden). Paste a new link to replace it' : 'https://…' ?>"></label>
            <button class="btn sm ghost" type="submit">Save link</button></form>
          <div class="btn-group" style="margin-top:10px;flex-wrap:wrap">
            <?php if ($c['import_url'] && $c['is_active']): ?>
              <form method="post" action="/dashboard/channels"><?= csrf_field() ?><input type="hidden" name="do" value="sync"><input type="hidden" name="connection_id" value="<?= (int)$c['id'] ?>"><button class="btn sm" type="submit">Sync now</button></form>
            <?php endif; ?>
            <form method="post" action="/dashboard/channels"><?= csrf_field() ?><input type="hidden" name="do" value="<?= $c['is_active'] ? 'pause' : 'resume' ?>"><input type="hidden" name="connection_id" value="<?= (int)$c['id'] ?>"><button class="btn sm ghost" type="submit"><?= $c['is_active'] ? 'Pause' : 'Resume' ?></button></form>
            <form method="post" action="/dashboard/channels" data-confirm="Create a new export link? The old link stops working at once and you must paste the new one into <?= h(ical_channel_label($c['channel'])) ?>."><?= csrf_field() ?><input type="hidden" name="do" value="token"><input type="hidden" name="connection_id" value="<?= (int)$c['id'] ?>"><button class="btn sm ghost" type="submit">New export link</button></form>
            <form method="post" action="/dashboard/channels" data-confirm="Remove this connection? Its OTA blocks leave your calendar."><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="connection_id" value="<?= (int)$c['id'] ?>"><button class="btn sm ghost" type="submit">Remove</button></form>
          </div>
          <?php endif; ?>
        </div>
      </details>
    </td></tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</section>

<?php if ($events): ?>
<section class="card" aria-labelledby="ev-h">
  <h2 id="ev-h">Upcoming OTA dates</h2>
  <p class="muted">Dates other sites have taken. If one is a real reservation, turn it into a booking so it counts in your reports.</p>
  <div class="table-wrap"><table class="table"><thead><tr><th>Nights</th><th>Room</th><th>From</th><th></th></tr></thead><tbody>
  <?php foreach ($events as $e): ?>
    <tr><td class="nowrap"><?= h(nice_date($e['start_date'])) ?> → <?= h(nice_date($e['end_date'])) ?></td><td><?= h($e['unit_name']) ?></td>
      <td><span class="badge ota"><?= h(ical_channel_label($e['channel'])) ?></span><?= $e['summary'] ? ' <span class="muted small">' . h($e['summary']) . '</span>' : '' ?></td>
      <td><?php if ($e['booking_id']): ?><a href="/dashboard/bookings/<?= (int)$e['booking_id'] ?>"><?= h($e['reference']) ?></a>
        <?php elseif (can('bookings.manage')): ?><a class="btn sm ghost" href="/dashboard/channels/events/<?= (int)$e['id'] ?>">Make booking</a><?php endif; ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
</section>
<?php endif; ?>

<?php if ($edit): ?>
<section class="card" id="add" aria-labelledby="add-h">
  <h2 id="add-h">Connect a channel</h2>
  <?php if (!$units): ?><p class="muted">Add rooms first under <a href="/dashboard/rooms">Rooms</a>.</p><?php else: ?>
  <form method="post" action="/dashboard/channels" class="form">
    <?= csrf_field() ?><input type="hidden" name="do" value="add">
    <div class="grid-2">
      <label>Room <select name="unit_id" required><?php foreach ($units as $u): ?><option value="<?= (int)$u['id'] ?>"><?= h($u['type_name'] . ' · ' . $u['name']) ?></option><?php endforeach; ?></select></label>
      <label>Channel <select name="channel" required><?php foreach (ICAL_CHANNELS as $k => $l): ?><option value="<?= h($k) ?>"><?= h($l) ?></option><?php endforeach; ?></select></label>
    </div>
    <label>Name (optional) <input type="text" name="name" maxlength="100" placeholder="e.g. Airbnb listing 12345"></label>
    <label>Import link from the OTA (iCal / .ics) <input type="url" name="import_url" placeholder="https://…"><small class="muted">Leave empty to only send our calendar to the OTA. The link is stored encrypted.</small></label>
    <button class="btn primary" type="submit">Connect</button>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="card callout" aria-labelledby="how-h">
  <h2 id="how-h">How to connect</h2>
  <details open><summary><strong>Booking.com</strong></summary><ol>
    <li>In the Booking.com extranet open <em>Rates &amp; Availability → Sync calendars</em>, then pick the room.</li>
    <li>Choose <em>Import calendar</em>: paste this room's <strong>Export link</strong> from above and name it "<?= BRAND ?>".</li>
    <li>Choose <em>Export calendar</em>, copy Booking.com's link, and paste it as the <strong>Import link</strong> here.</li>
    <li>Booking.com supports one room per calendar, so connect each room separately.</li></ol></details>
  <details><summary><strong>Airbnb</strong></summary><ol>
    <li>On Airbnb open <em>Calendar → Availability → Connect to another website</em> (under "Connect calendars") for the listing.</li>
    <li>Paste this room's <strong>Export link</strong> and name it "<?= BRAND ?>".</li>
    <li>Under <em>Export calendar</em> copy Airbnb's link and paste it as the <strong>Import link</strong> here.</li></ol></details>
  <details><summary><strong>Agoda, Expedia, Vrbo and others</strong></summary><p>Look for "iCal", "calendar sync" or "import/export calendar" in the extranet. The steps are the same: give them our export link, and paste theirs here.</p></details>
</section>

<?php if ($owner): ?>
<section class="card" aria-labelledby="set-h">
  <h2 id="set-h">Settings</h2>
  <form method="post" action="/dashboard/channels" class="form"><?= csrf_field() ?><input type="hidden" name="do" value="settings">
    <label class="check"><input type="checkbox" name="export_other" value="1"<?= $p['ical_export_other_channels'] ? ' checked' : '' ?>> Send dates taken on one OTA to the other OTAs (recommended)</label>
    <label class="check"><input type="checkbox" name="ota_occupied" value="1"<?= $p['report_ota_blocks_occupied'] ? ' checked' : '' ?>> Count OTA dates as occupied nights in reports (no revenue until you make them a booking)</label>
    <button class="btn" type="submit">Save settings</button>
  </form>
</section>
<?php endif;
layout_end();
