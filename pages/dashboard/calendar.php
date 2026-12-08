<?php
declare(strict_types=1);

// Calendar grid: rows = units grouped by room type, columns = nights. Block / unblock date ranges.
$pid = tenant_id();
$p = current_property();
$edit = can('calendar.edit');

if (is_post()) {
    $units = $_POST['units'] ?? [];
    $units = is_array($units) ? $units : [];
    $from = post('from');
    $to = post('to') ?: $from;
    $res = post('do') === 'unblock'
        ? unblock_dates($pid, $units, $from, $to)
        : block_dates($pid, $units, $from, $to, post('reason', 'owner_block'), post('note'), (int)current_user()['id']);
    if ($res['ok']) {
        flash(post('do') === 'unblock'
            ? ($res['count'] ? "Unblocked {$res['count']} room-night" . ($res['count'] === 1 ? '' : 's') . '.' : 'Those nights weren\'t blocked, so nothing changed.')
            : "Blocked {$res['count']} room-night" . ($res['count'] === 1 ? '' : 's') . '.');
    } else {
        flash($res['error'], 'err');
    }
    redirect('/dashboard/calendar?start=' . rawurlencode(valid_date(post('start')) ? post('start') : date('Y-m-d')) . '&days=' . (post('days') === '30' ? 30 : 14));
}

$today = date('Y-m-d');
$start = valid_date(query('start')) ? query('start') : $today;
$days = query('days') === '30' ? 30 : 14;
$end = add_days($start, $days);
$dates = date_range($start, $end);

$types = scoped_rows('room_types', 'is_active = 1', [], 'sort_order, id');
$unitsByType = [];
foreach (rows('SELECT * FROM units WHERE property_id = ? ORDER BY CHAR_LENGTH(name), name', [$pid]) as $u) $unitsByType[(int)$u['room_type_id']][] = $u;
$cells = calendar_cells($pid, $start, $end);
// Units guests could book each night (same rules as the booking page, including whole-property room types).
$freeByDate = [];
foreach ($dates as $d) $freeByDate[$d] = free_units_by_type($pid, $d, add_days($d, 1));

// Booking summaries for booked / held cells in view.
$bookingIds = [];
foreach ($cells as $byDate) foreach ($byDate as $c) if ($c['booking_id']) $bookingIds[$c['booking_id']] = true;
$bookings = [];
if ($bookingIds) {
    $ids = array_keys($bookingIds);
    $in = implode(',', array_fill(0, count($ids), '?'));
    foreach (rows("SELECT id, reference, guest_name, check_in, check_out, status, awaiting_approval, adults, children FROM bookings WHERE property_id = ? AND id IN ($in)", [$pid, ...$ids]) as $b) $bookings[(int)$b['id']] = $b;
}
$stateLabel = ['available' => 'Available', 'owner_block' => 'Owner block', 'maintenance' => 'Maintenance', 'booking_hold' => 'On hold (checkout in progress)', 'booked' => 'Booked', 'ota_block' => 'OTA (Booking.com, Airbnb…)'];
$weekend = weekend_nights($p);
$qs = fn(string $s, int $d) => '/dashboard/calendar?start=' . $s . '&days=' . $d;

layout_start('Calendar', ['zone' => 'dashboard']);
page_head('Calendar', $edit ? 'Tap a night, then another night, to pick a range. Then block or unblock it below.' : 'Availability of every room.');
?>
<div class="cal-bar">
  <div class="btn-group">
    <a class="btn sm" href="<?= h($qs(add_days($start, -$days), $days)) ?>" aria-label="Previous <?= $days ?> days">‹</a>
    <a class="btn sm" href="<?= h($qs($today, $days)) ?>">Today</a>
    <a class="btn sm" href="<?= h($qs(add_days($start, $days), $days)) ?>" aria-label="Next <?= $days ?> days">›</a>
  </div>
  <form method="get" action="/dashboard/calendar" class="filters">
    <label class="sr-only" for="cal_start">Jump to date</label><input type="date" id="cal_start" name="start" value="<?= h($start) ?>">
    <label class="sr-only" for="cal_days">Days shown</label>
    <select id="cal_days" name="days"><option value="14"<?= $days === 14 ? ' selected' : '' ?>>14 days</option><option value="30"<?= $days === 30 ? ' selected' : '' ?>>30 days</option></select>
    <button class="btn sm" type="submit">Go</button>
  </form>
  <ul class="cal-legend" aria-label="Legend">
    <?php foreach ($stateLabel as $k => $l): ?><li><span class="sw c-<?= h($k) ?>"></span><?= h($k === 'booking_hold' ? 'On hold' : $l) ?></li><?php endforeach; ?>
  </ul>
</div>

<?php if (!$types): ?>
  <div class="card empty"><p>Add room types and units under <a href="/dashboard/rooms">Rooms</a> to see the calendar.</p></div>
<?php else: ?>
<div class="cal-wrap card" data-calendar>
<table class="cal">
  <thead><tr><th class="cal-unit" scope="col">Room</th>
    <?php foreach ($dates as $d): $w = in_array((int)date('w', strtotime($d)), $weekend, true); ?>
      <th scope="col" class="<?= $d === $today ? 'today ' : '' ?><?= $w ? 'wknd' : '' ?>"><small><?= h(date('D', strtotime($d))) ?></small><b><?= h(date('j', strtotime($d))) ?></b><small><?= date('j', strtotime($d)) === '1' || $d === $start ? h(date('M', strtotime($d))) : '&nbsp;' ?></small></th>
    <?php endforeach; ?></tr></thead>
  <?php foreach ($types as $t): $list = $unitsByType[(int)$t['id']] ?? []; ?>
  <tbody>
    <tr class="cal-type"><th scope="rowgroup" colspan="<?= count($dates) + 1 ?>"><a href="/dashboard/rooms/<?= (int)$t['id'] ?>"><?= h($t['name']) ?></a></th></tr>
    <tr class="cal-free"><th scope="row" class="cal-unit"><small>Units free</small></th>
      <?php foreach ($dates as $d):
          $free = count($freeByDate[$d][(int)$t['id']] ?? []); ?>
        <td class="<?= $free === 0 ? 'none' : '' ?>"><?= $free ?></td>
      <?php endforeach; ?></tr>
    <?php if (!$list): ?><tr><th scope="row" class="cal-unit muted small">No units</th><td colspan="<?= count($dates) ?>"></td></tr><?php endif; ?>
    <?php foreach ($list as $u): $uid = (int)$u['id']; ?>
      <tr data-unit="<?= $uid ?>">
        <th scope="row" class="cal-unit"><?= h($u['name']) ?><?= $u['status'] !== 'active' ? ' ' . badge(UNIT_STATUSES[$u['status']], $u['status'] === 'maintenance' ? 'warn' : '') : '' ?></th>
        <?php foreach ($dates as $d):
            $c = $cells[$uid][$d] ?? null;
            $state = $c['state'] ?? 'available';
            $b = $c && $c['booking_id'] ? ($bookings[$c['booking_id']] ?? null) : null;
            $title = $u['name'] . ', ' . date('D j M', strtotime($d)) . ': ' . $stateLabel[$state] . ($c && $c['note'] ? ' — ' . $c['note'] : '')
                . ($b ? ' — ' . $b['reference'] . ', ' . $b['guest_name'] . ' (' . date('j M', strtotime($b['check_in'])) . ' – ' . date('j M', strtotime($b['check_out'])) . ')' : '');
            $cls = 'c-' . $state . ($u['status'] !== 'active' ? ' c-off' : '') . ($d === $today ? ' today' : '');
            $data = ' data-date="' . h($d) . '"';
            if ($b) $data .= ' data-booking="' . h(e_json(['id' => (int)$b['id'], 'ref' => $b['reference'], 'guest' => $b['guest_name'], 'in' => nice_date($b['check_in']), 'out' => nice_date($b['check_out']), 'status' => booking_status_label($b), 'guests' => $b['adults'] . ' adults' . ($b['children'] ? ', ' . $b['children'] . ' children' : '')])) . '"'; ?>
          <td class="<?= h($cls) ?>"<?= $data ?> title="<?= h($title) ?>"><?php if ($edit || $b): ?><button type="button" aria-label="<?= h($title) ?>"></button><?php else: ?><span class="sr-only"><?= h($stateLabel[$state]) ?></span><?php endif; ?></td>
        <?php endforeach; ?>
      </tr>
    <?php endforeach; ?>
  </tbody>
  <?php endforeach; ?>
</table>
</div>

<div class="cal-pop" id="cal-pop" role="dialog" aria-modal="false" aria-labelledby="cal-pop-ref" hidden>
  <button type="button" class="icon-btn cal-pop-x" data-pop-close aria-label="Close">×</button>
  <p class="muted small">Booking</p><h3 id="cal-pop-ref"></h3><p data-f="guest"></p><p class="small" data-f="dates"></p><p class="small" data-f="meta"></p><a class="btn pri" data-f="link" href="/dashboard/bookings">Open booking</a>
</div>

<?php if ($edit): ?>
<form method="post" action="/dashboard/calendar" class="card form cal-form" id="block-form">
  <?= csrf_field() ?><input type="hidden" name="start" value="<?= h($start) ?>"><input type="hidden" name="days" value="<?= $days ?>">
  <h2>Block or unblock nights</h2>
  <fieldset class="field"><legend>Rooms</legend>
    <div class="check-grid">
      <?php foreach ($types as $t): foreach ($unitsByType[(int)$t['id']] ?? [] as $u): ?>
        <label class="check-pill"><input type="checkbox" name="units[]" value="<?= (int)$u['id'] ?>"> <span><?= h($u['name']) ?></span></label>
      <?php endforeach; endforeach; ?>
    </div>
  </fieldset>
  <div class="grid-2">
    <?= field('from', ['label' => 'First night', 'type' => 'date', 'required' => true], '') ?>
    <?= field('to', ['label' => 'Last night', 'type' => 'date', 'required' => true, 'help' => 'Blocked nights include this one.'], '') ?>
  </div>
  <div class="grid-2">
    <?= field('reason', ['label' => 'Reason', 'type' => 'select', 'options' => BLOCK_REASONS, 'required' => true], 'owner_block') ?>
    <?= field('note', ['label' => 'Note', 'maxlen' => 255, 'placeholder' => 'e.g. family visit, painting'], '') ?>
  </div>
  <p class="muted small">Booked nights and nights on hold can't be blocked or unblocked here.</p>
  <div class="form-actions">
    <button class="btn pri" type="submit" name="do" value="block">Block nights</button>
    <button class="btn" type="submit" name="do" value="unblock" formnovalidate>Unblock nights</button>
  </div>
</form>
<?php endif; ?>
<?php endif; ?>
<?php layout_end();
