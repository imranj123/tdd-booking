<?php
declare(strict_types=1);

// Rates: base rates (from room types), seasons, weekend nights and a month preview.
$pid = tenant_id();
$p = current_property();
$edit = can('inventory.edit');
$cur = $p['currency'];

if (is_post()) {
    if (post('do') === 'weekend') {
        $days = $_POST['weekend'] ?? [];
        $days = is_array($days) ? array_values(array_unique(array_filter(array_map('intval', $days), fn($d) => $d >= 0 && $d <= 6))) : [];
        sort($days);
        update_current_property(['weekend_nights' => e_json($days)]);
        log_activity('rates.weekend_changed', ['property_id' => $pid, 'meta' => ['from' => weekend_nights($p), 'to' => $days]]);
        flash($days ? 'Weekend nights saved.' : 'Saved. No night counts as a weekend now, so weekend rates are never used.');
    } elseif (post('do') === 'delete') {
        $s = scoped_find('rate_seasons', (int)post('season_id'));
        if (!$s) abort(404);
        scoped_delete('rate_seasons', (int)$s['id']);
        log_activity('rates.season_deleted', ['property_id' => $pid, 'entity_type' => 'rate_season', 'entity_id' => (int)$s['id'],
            'meta' => array_intersect_key($s, array_flip(['name', 'room_type_id', 'start_date', 'end_date', 'nightly_rate', 'weekend_rate', 'min_nights']))]);
        flash("Season \"{$s['name']}\" deleted.");
    } else {
        abort(400);
    }
    redirect('/dashboard/rates');
}

$types = scoped_rows('room_types', 'is_active = 1', [], 'sort_order, id');
$typeNames = array_column($types, 'name', 'id');
$filter = query('show', 'current');
$seasons = rows('SELECT s.*, rt.name AS room_type_name FROM rate_seasons s LEFT JOIN room_types rt ON rt.id = s.room_type_id AND rt.property_id = s.property_id
                 WHERE s.property_id = ?' . ($filter === 'all' ? '' : ' AND s.end_date >= ?') . ' ORDER BY s.start_date, rt.sort_order, s.id',
    $filter === 'all' ? [$pid] : [$pid, date('Y-m-d')]);
$weekend = weekend_nights($p);

// Preview: one room type × one month.
$pvType = null;
foreach ($types as $t) if ((string)$t['id'] === query('room_type')) $pvType = $t;
$pvType ??= $types[0] ?? null;
$month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', query('month')) ? query('month') : date('Y-m');
$monthStart = "$month-01";
$monthEnd = date('Y-m-d', strtotime("$monthStart +1 month"));
$plan = $pvType ? rate_plan($p, $pvType, $monthStart, $monthEnd) : [];

layout_start('Rates', ['zone' => 'dashboard']);
page_head('Rates', 'Base rates apply on nights no season covers. A season sets the rate and minimum stay for its dates.',
    ($edit ? '<a class="btn pri" href="/dashboard/rates/seasons/new">Add season</a>' : '') . (feature_on('price_suggestions', tenant_id()) && can('reports.view') ? ' <a class="btn" href="/dashboard/rates/suggestions">Price suggestions</a>' : ''));
?>
<div class="grid-main">
<section class="card">
  <h2>Base rates</h2>
  <?php if (!$types): ?><p class="muted">Add room types first, under <a href="/dashboard/rooms">Rooms</a>.</p><?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Room type</th><th class="num">Base / night</th><th class="num">Extra adult</th><th class="num">Extra child</th></tr></thead>
    <tbody><?php foreach ($types as $t): ?>
      <tr><td><a href="/dashboard/rooms/<?= (int)$t['id'] ?>"><?= h($t['name']) ?></a></td><td class="num"><?= h(money($t['base_rate'], $cur)) ?></td>
        <td class="num"><?= h(money($t['extra_adult_rate'], $cur)) ?></td><td class="num"><?= h(money($t['extra_child_rate'], $cur)) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <p class="muted small">Change these on each room type.</p>
  <?php endif; ?>
</section>

<section class="card">
  <h2>Weekend nights</h2>
  <p class="muted small">A season's weekend rate applies on these nights. The night is named by the day it starts: "Friday" is Friday to Saturday.</p>
  <form method="post" action="/dashboard/rates"><?= csrf_field() ?><input type="hidden" name="do" value="weekend">
    <fieldset<?= $edit ? '' : ' disabled' ?>><legend class="sr-only">Weekend nights</legend>
    <div class="check-grid">
      <?php foreach ([1, 2, 3, 4, 5, 6, 0] as $d): ?>
        <label class="check-pill"><input type="checkbox" name="weekend[]" value="<?= $d ?>"<?= in_array($d, $weekend, true) ? ' checked' : '' ?>> <span><?= h(WEEKDAY_NAMES[$d]) ?></span></label>
      <?php endforeach; ?>
    </div></fieldset>
    <?php if ($edit): ?><div class="form-actions"><button class="btn" type="submit">Save weekend nights</button></div><?php endif; ?>
  </form>
</section>
</div>

<section class="card">
  <div class="card-head"><h2>Seasons</h2>
    <nav class="tabs sm" aria-label="Seasons"><a href="/dashboard/rates"<?= $filter === 'all' ? '' : ' class="on"' ?>>Current &amp; future</a><a href="/dashboard/rates?show=all"<?= $filter === 'all' ? ' class="on"' : '' ?>>All</a></nav></div>
  <?php if (!$seasons): ?><p class="muted">No seasons. Every night uses the base rate and a 1-night minimum.</p><?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Season</th><th>Room type</th><th>Nights</th><th class="num">Nightly</th><th class="num">Weekend</th><th class="num">Min nights</th><?php if ($edit): ?><th></th><?php endif; ?></tr></thead>
    <tbody><?php foreach ($seasons as $s): ?>
      <tr>
        <td><b><?= h($s['name']) ?></b></td>
        <td><?= h($s['room_type_name'] ?? 'All room types') ?></td>
        <td class="nowrap"><?= h(nice_date($s['start_date'])) ?> – <?= h(nice_date($s['end_date'])) ?></td>
        <td class="num"><?= h(money($s['nightly_rate'], $cur)) ?></td>
        <td class="num"><?= $s['weekend_rate'] === null ? '<span class="muted">same</span>' : h(money($s['weekend_rate'], $cur)) ?></td>
        <td class="num"><?= (int)$s['min_nights'] ?></td>
        <?php if ($edit): ?><td class="nowrap"><a class="btn sm" href="/dashboard/rates/seasons/<?= (int)$s['id'] ?>">Edit</a>
          <form method="post" action="/dashboard/rates" class="inline" data-confirm="Delete the season &quot;<?= h($s['name']) ?>&quot;?"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="season_id" value="<?= (int)$s['id'] ?>"><button class="btn sm danger" type="submit">Delete</button></form></td><?php endif; ?>
      </tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</section>

<?php if ($pvType): ?>
<section class="card" id="preview">
  <div class="card-head"><h2>Rate preview</h2></div>
  <form method="get" action="/dashboard/rates#preview" class="filters">
    <label for="pv_rt">Room type</label>
    <select id="pv_rt" name="room_type"><?php foreach ($types as $t): ?><option value="<?= (int)$t['id'] ?>"<?= (int)$t['id'] === (int)$pvType['id'] ? ' selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach; ?></select>
    <label for="pv_m">Month</label><input type="month" id="pv_m" name="month" value="<?= h($month) ?>">
    <button class="btn" type="submit">Show</button>
  </form>
  <div class="table-wrap"><table class="table rate-preview">
    <thead><tr><th>Night</th><th>Season</th><th class="num">Rate</th><th class="num">Min nights</th></tr></thead>
    <tbody><?php foreach ($plan as $d => $n): ?>
      <tr class="<?= $n['weekend'] ? 'weekend' : '' ?>">
        <td class="nowrap"><?= h(date('D j M', strtotime($d))) ?><?= $n['weekend'] ? ' ' . badge('Weekend') : '' ?></td>
        <td><?= $n['season'] ? h($n['season']) : '<span class="muted">Base rate</span>' ?></td>
        <td class="num"><?= h(money($n['rate'], $cur)) ?></td>
        <td class="num"><?= (int)$n['min_nights'] ?></td>
      </tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <p class="muted small">Minimum nights apply to stays that start on that night.</p>
</section>
<?php endif; ?>
<?php layout_end();
