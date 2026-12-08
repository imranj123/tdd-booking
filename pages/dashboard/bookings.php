<?php
declare(strict_types=1);

// Bookings list for the current property: tabs, filters, search, sort, pagination and CSV export (/dashboard/bookings/export).
$pid = tenant_id();
$p = current_property();
$today = property_today($p);
$perPage = 25;

$tabs = [
    'upcoming' => ['Upcoming', "b.status IN ('confirmed','pending','payment_conflict') AND b.check_out > ? AND NOT (b.status = 'pending' AND b.awaiting_approval = 0)", [$today]],
    'arrivals' => ['Arrivals today', "b.status = 'confirmed' AND b.check_in = ?", [$today]],
    'in_house' => ['In house', "b.status = 'checked_in'", []],
    'departures' => ['Departures today', "b.status = 'checked_in' AND b.check_out = ?", [$today]],
    'attention' => ['Needs action', "(b.status = 'payment_conflict' OR (b.status = 'pending' AND b.awaiting_approval = 1))", []],
    'all' => ['All', "b.status <> 'expired'", []],
];
$tab = isset($tabs[query('tab')]) ? query('tab') : 'upcoming';
$status = array_key_exists(query('status'), BOOKING_STATUS_LABELS) ? query('status') : '';
$source = array_key_exists(query('source'), BOOKING_SOURCES) ? query('source') : '';
$from = valid_date(query('from')) ? query('from') : '';
$to = valid_date(query('to')) ? query('to') : '';
$s = mb_substr(query('q'), 0, 100);
$sorts = ['check_in' => 'b.check_in ASC, b.id', 'check_in_desc' => 'b.check_in DESC, b.id DESC', 'created' => 'b.created_at DESC, b.id DESC', 'total' => 'b.total DESC, b.id DESC'];
$sort = isset($sorts[query('sort')]) ? query('sort') : ($tab === 'all' ? 'created' : 'check_in');

$where = ['b.property_id = ?'];
$args = [$pid];
if ($status === '') { $where[] = $tabs[$tab][1]; array_push($args, ...$tabs[$tab][2]); }
else { $where[] = 'b.status = ?'; $args[] = $status; }
if ($source !== '') { $where[] = 'b.source = ?'; $args[] = $source; }
if ($from !== '') { $where[] = 'b.check_out > ?'; $args[] = $from; }
if ($to !== '') { $where[] = 'b.check_in <= ?'; $args[] = $to; }
if ($s !== '') {
    $like = '%' . addcslashes($s, '%_\\') . '%';
    $where[] = '(b.reference LIKE ? OR b.guest_name LIKE ? OR b.guest_email LIKE ? OR b.guest_phone LIKE ?)';
    array_push($args, $like, $like, $like, $like);
}
$w = implode(' AND ', $where);
$select = "SELECT b.*, (SELECT GROUP_CONCAT(CONCAT(rt.name, IF(u.name IS NULL, '', CONCAT(' · ', u.name))) ORDER BY br.id SEPARATOR ', ')
    FROM booking_rooms br JOIN room_types rt ON rt.id = br.room_type_id AND rt.property_id = br.property_id
    LEFT JOIN units u ON u.id = br.unit_id AND u.property_id = br.property_id WHERE br.property_id = b.property_id AND br.booking_id = b.id) AS rooms
    FROM bookings b WHERE $w ORDER BY " . $sorts[$sort];

if (!empty($params['csv'])) {
    $out = fopen('php://temp', 'w+');
    fputcsv($out, ['Reference', 'Status', 'Payment', 'Source', 'Guest', 'Email', 'Phone', 'Country', 'Check-in', 'Check-out', 'Nights', 'Adults', 'Children', 'Rooms', 'Currency', 'Total', 'Paid', 'Balance', 'Created']);
    foreach (rows($select, $args) as $b) {
        $cells = [$b['reference'], booking_status_label($b), PAYMENT_STATUS_LABELS[$b['payment_status']] ?? $b['payment_status'], $b['source'], $b['guest_name'], $b['guest_email'], $b['guest_phone'],
            $b['guest_country'], $b['check_in'], $b['check_out'], $b['nights'], $b['adults'], $b['children'], $b['rooms'], $b['currency'], $b['total'], $b['amount_paid'],
            from_cents(to_cents($b['total']) - to_cents($b['amount_paid'])), $b['created_at']];
        // Stop spreadsheet formula injection from guest-typed text.
        fputcsv($out, array_map(fn($c) => is_string($c) && preg_match('/^[=+\-@\t\r]/', $c) ? "'" . $c : $c, $cells));
    }
    rewind($out);
    log_activity('bookings.exported', ['property_id' => $pid, 'meta' => ['tab' => $tab, 'status' => $status]]);
    throw new Halt(200, (string)stream_get_contents($out), ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="bookings-' . $p['slug'] . '-' . date('Ymd') . '.csv"']);
}

$total = (int)val("SELECT COUNT(*) FROM bookings b WHERE $w", $args);
$pages = max(1, (int)ceil($total / $perPage));
$page = min($pages, max(1, (int)query('page', '1')));
$list = rows($select . " LIMIT $perPage OFFSET " . (($page - 1) * $perPage), $args);
$counts = [];
foreach ($tabs as $k => $t) $counts[$k] = (int)val("SELECT COUNT(*) FROM bookings b WHERE b.property_id = ? AND {$t[1]}", array_merge([$pid], $t[2]));
$state = array_filter(['tab' => $tab, 'status' => $status, 'source' => $source, 'from' => $from, 'to' => $to, 'q' => $s, 'sort' => query('sort')]);
$link = fn(array $o) => '/dashboard/bookings?' . http_build_query(array_filter($o + $state));

layout_start('Bookings', ['zone' => 'dashboard']);
page_head('Bookings', number_format($total) . ' found',
    '<a class="btn" href="/dashboard/bookings/export?' . h(http_build_query($state)) . '">Export CSV</a>' . (can('bookings.manage') ? ' <a class="btn pri" href="/dashboard/bookings/new">New booking</a>' : ''));
?>
<nav class="tabs" aria-label="Booking views">
  <?php foreach ($tabs as $k => $t): ?><a href="/dashboard/bookings?tab=<?= h($k) ?>"<?= $k === $tab && $status === '' ? ' class="on" aria-current="page"' : '' ?>><?= h($t[0]) ?><?= $k !== 'all' && $counts[$k] ? ' (' . $counts[$k] . ')' : '' ?></a><?php endforeach; ?>
</nav>
<form method="get" action="/dashboard/bookings" class="filters">
  <input type="hidden" name="tab" value="<?= h($tab) ?>">
  <input type="search" name="q" value="<?= h($s) ?>" placeholder="Reference, name, email, phone" aria-label="Search">
  <select name="status" aria-label="Status"><option value="">Any status</option><?php foreach (BOOKING_STATUS_LABELS as $k => $l): ?><option value="<?= h($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select>
  <select name="source" aria-label="Source"><option value="">Any source</option><?php foreach (BOOKING_SOURCES as $k => $l): ?><option value="<?= h($k) ?>"<?= $source === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select>
  <label class="small">Staying from <input type="date" name="from" value="<?= h($from) ?>"></label>
  <label class="small">to <input type="date" name="to" value="<?= h($to) ?>"></label>
  <select name="sort" aria-label="Sort"><?php foreach (['check_in' => 'Check-in (soonest)', 'check_in_desc' => 'Check-in (latest)', 'created' => 'Newest booked', 'total' => 'Highest value'] as $k => $l): ?><option value="<?= h($k) ?>"<?= $sort === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select>
  <button class="btn" type="submit">Apply</button>
  <?php if ($s || $status || $source || $from || $to): ?><a class="btn ghost" href="/dashboard/bookings?tab=<?= h($tab) ?>">Clear</a><?php endif; ?>
</form>
<?php if (!$list): ?>
  <div class="card empty"><p>No bookings here yet.</p></div>
<?php else: ?>
<div class="table-wrap card">
<table class="table">
  <thead><tr><th>Reference</th><th>Guest</th><th>Stay</th><th>Rooms</th><th>Status</th><th class="num">Total</th><th class="num">Paid</th></tr></thead>
  <tbody>
  <?php foreach ($list as $b): ?>
    <tr>
      <td class="nowrap"><a href="/dashboard/bookings/<?= (int)$b['id'] ?>"><b><?= h($b['reference']) ?></b></a><br><small class="muted"><?= h(BOOKING_SOURCES[$b['source']] ?? $b['source']) ?></small></td>
      <td><?= h($b['guest_name']) ?><br><small class="muted"><?= h($b['guest_phone']) ?></small></td>
      <td class="nowrap"><?= h(nice_date($b['check_in'])) ?> → <?= h(nice_date($b['check_out'])) ?><br><small class="muted"><?= (int)$b['nights'] ?> night<?= (int)$b['nights'] === 1 ? '' : 's' ?></small></td>
      <td class="small"><?= h($b['rooms']) ?><?php if ((float)($b['addons_total'] ?? 0) > 0): foreach (booking_addon_rows($b) as $l): $inf = json_decode((string)$l['info'], true) ?: []; ?><br><span class="badge">+ <?= h($l['name']) ?><?= $l['pricing_type'] === 'per_item' && (int)$l['quantity'] > 1 ? ' × ' . (int)$l['quantity'] : '' ?></span><?= $inf && $tab === 'arrivals' ? ' <small class="muted">' . h(implode(' · ', array_map(fn($k, $v) => "$k: $v", array_keys($inf), $inf))) . '</small>' : '' ?><?php endforeach; endif; ?></td>
      <td><?= booking_status_badge($b) ?></td>
      <td class="num nowrap"><?= h(money($b['total'], $b['currency'])) ?></td>
      <td class="num nowrap"><?= h(money($b['amount_paid'], $b['currency'])) ?><br><small class="muted"><?= h(PAYMENT_STATUS_LABELS[$b['payment_status']] ?? '') ?></small></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php if ($pages > 1): ?>
<nav class="pager" aria-label="Pages">
  <?php if ($page > 1): ?><a class="btn ghost" href="<?= h($link(['page' => $page - 1])) ?>">Previous</a><?php endif; ?>
  <span class="muted small">Page <?= $page ?> of <?= $pages ?></span>
  <?php if ($page < $pages): ?><a class="btn ghost" href="<?= h($link(['page' => $page + 1])) ?>">Next</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php endif;
layout_end();
