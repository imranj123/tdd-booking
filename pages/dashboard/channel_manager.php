<?php
declare(strict_types=1);

// Channel manager groundwork: map room types to a provider's room IDs, and see changes waiting to be sent.
// No provider is connected, so nothing is sent; iCal stays the only sync.
$pid = tenant_id();
$types = scoped_rows('room_types', 'is_active = 1', [], 'sort_order, id');
$maps = [];
foreach (scoped_rows('channel_mappings', '1 = 1', [], 'provider, room_type_id') as $m) $maps[$m['provider']][(int)$m['room_type_id']] = $m;
$provider = isset(CHANNEL_PROVIDERS[$_GET['provider'] ?? '']) ? $_GET['provider'] : array_key_first(CHANNEL_PROVIDERS);

if (is_post()) {
    $provider = isset(CHANNEL_PROVIDERS[post('provider')]) ? post('provider') : null;
    if (!$provider) { flash('Choose a provider.', 'err'); redirect('/dashboard/channels/manager'); }
    $saved = 0;
    foreach ($types as $t) {
        $tid = (int)$t['id'];
        $room = mb_substr(trim((string)($_POST['room'][$tid] ?? '')), 0, 100);
        $rate = mb_substr(trim((string)($_POST['rate'][$tid] ?? '')), 0, 100);
        $old = $maps[$provider][$tid] ?? null;
        if ($room === '') {
            if ($old) { scoped_delete('channel_mappings', (int)$old['id']); $saved++; }
            continue;
        }
        if ($old) scoped_update('channel_mappings', (int)$old['id'], ['external_room_id' => $room, 'external_rate_id' => $rate ?: null]);
        else scoped_insert('channel_mappings', ['provider' => $provider, 'room_type_id' => $tid, 'external_room_id' => $room, 'external_rate_id' => $rate ?: null, 'created_at' => now()]);
        $saved++;
    }
    log_activity('channel.mapping_saved', ['property_id' => $pid, 'meta' => ['provider' => $provider, 'rows' => $saved]]);
    flash('Mappings saved.');
    redirect('/dashboard/channels/manager?provider=' . urlencode($provider));
}

$waiting = array_slice(scoped_rows('channel_outbox', "status = 'pending'", [], 'updated_at DESC'), 0, 50);
$names = array_column($types, 'name', 'id');
layout_start('Channel manager', ['zone' => 'dashboard', 'active' => '/dashboard/channels']);
page_head('Channel manager', 'Getting ready for a two-way connection with Booking.com, Airbnb and others through a channel manager.', '<a class="btn ghost" href="/dashboard/channels">Back to channels</a>');
?>
<p class="flash info">No channel manager is connected yet. Your calendars still sync over iCal, which is <b>not real-time</b>: Airbnb and Booking.com decide when they read it, so a double booking is still possible. The list below shows what would be sent once a connection is set up.</p>
<section class="card">
  <h2>Room mappings</h2>
  <p class="muted small">Copy each room's ID (and rate plan ID, if it has one) from the channel manager. Leave a room empty to remove its mapping.</p>
  <p><?php foreach (CHANNEL_PROVIDERS as $k => $label): ?><a class="btn <?= $k === $provider ? 'pri' : 'ghost' ?> small" href="/dashboard/channels/manager?provider=<?= h($k) ?>"><?= h($label) ?></a> <?php endforeach; ?></p>
  <?php if (!$types): ?><p class="muted">Add room types first.</p><?php else: ?>
  <form method="post" action="/dashboard/channels/manager" class="form"><?= csrf_field() ?><input type="hidden" name="provider" value="<?= h($provider) ?>">
    <div class="table-wrap"><table class="table"><thead><tr><th>Room type</th><th>Room ID at <?= h(CHANNEL_PROVIDERS[$provider]) ?></th><th>Rate plan ID</th></tr></thead><tbody>
    <?php foreach ($types as $t): $m = $maps[$provider][(int)$t['id']] ?? null; ?>
      <tr><td><?= h($t['name']) ?></td>
        <td><input name="room[<?= (int)$t['id'] ?>]" maxlength="100" value="<?= h($m['external_room_id'] ?? '') ?>" aria-label="Room ID for <?= h($t['name']) ?>"></td>
        <td><input name="rate[<?= (int)$t['id'] ?>]" maxlength="100" value="<?= h($m['external_rate_id'] ?? '') ?>" aria-label="Rate plan ID for <?= h($t['name']) ?>"></td></tr>
    <?php endforeach; ?></tbody></table></div>
    <?php if (can('inventory.edit')): ?><button class="btn pri" type="submit">Save mappings</button><?php endif; ?>
  </form>
  <?php endif; ?>
</section>
<section class="card">
  <h2>Changes waiting to be sent</h2>
  <?php if (!$waiting): ?><p class="muted">Nothing waiting. Changes appear here only for mapped rooms.</p><?php else: ?>
  <div class="table-wrap"><table class="table"><thead><tr><th>Provider</th><th>What</th><th>Room type</th><th>Nights</th><th>Last change</th></tr></thead><tbody>
  <?php foreach ($waiting as $w): ?><tr><td><?= h(CHANNEL_PROVIDERS[$w['provider']] ?? $w['provider']) ?></td><td><?= $w['kind'] === 'rates' ? 'Rates' : 'Availability' ?></td><td><?= h($names[$w['room_type_id']] ?? '—') ?></td>
    <td class="small"><?= h(nice_date($w['date_from'])) ?> – <?= h(nice_date(add_days($w['date_to'], -1))) ?></td><td class="small"><?= h(nice_datetime($w['updated_at'])) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <p class="muted small">Waiting changes older than 30 days are removed every night.</p>
  <?php endif; ?>
</section>
<?php layout_end();
