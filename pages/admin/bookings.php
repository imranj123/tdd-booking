<?php
declare(strict_types=1);

// Super admin: bookings across all properties, and confirmed value per property per month (what commission is worked out on).
$pid = (int)query('property_id');
$q = mb_substr(query('q'), 0, 100);
$perPage = 50;
// The demo property and test bookings are never real business.
$where = ["b.status <> 'expired'", 'b.property_id NOT IN (SELECT id FROM properties WHERE is_demo = 1)'];
$args = [];
if ($pid) { $where[] = 'b.property_id = ?'; $args[] = $pid; }
if ($q !== '') { $like = '%' . addcslashes($q, '%_\\') . '%'; $where[] = '(b.reference LIKE ? OR b.guest_name LIKE ? OR b.guest_email LIKE ?)'; array_push($args, $like, $like, $like); }
$w = implode(' AND ', $where);
$total = (int)val("SELECT COUNT(*) FROM bookings b WHERE $w", $args);
$pages = max(1, (int)ceil($total / $perPage));
$page = min($pages, max(1, (int)query('page', '1')));
$list = rows("SELECT b.*, p.name AS property_name FROM bookings b JOIN properties p ON p.id = b.property_id WHERE $w ORDER BY b.id DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage), $args);
// Commission here uses the same rules as the statements (plan sources, tax base, refunds, no-shows).
$plans = [];
foreach (rows('SELECT p.id AS pid, pl.* FROM properties p JOIN plans pl ON pl.id = p.plan_id') as $pl) $plans[(int)$pl['pid']] = $pl;
$monthly = [];
foreach (rows("SELECT b.id, b.property_id, b.source, b.status, b.currency, b.total, b.amount_paid, b.service_charge, b.vat, b.override_reason, b.commission_rate_snapshot, b.confirmed_at,
        CASE WHEN b.override_reason IS NULL THEN NULL ELSE b.price_breakdown END AS price_breakdown, p.name, " . BOOKING_REFUNDED_SQL . " AS refunded_sum
    FROM bookings b JOIN properties p ON p.id = b.property_id
    WHERE b.status IN ('confirmed', 'checked_in', 'checked_out', 'no_show') AND b.is_test = 0 AND p.is_demo = 0 AND b.confirmed_at >= ?" . ($pid ? ' AND b.property_id = ?' : '') . "
    ORDER BY b.confirmed_at DESC", array_merge([date('Y-m-01', strtotime(date('Y-m-01') . ' -11 months'))], $pid ? [$pid] : [])) as $b) {
    $ym = substr($b['confirmed_at'], 0, 7);
    $m = &$monthly["$ym|{$b['name']}|{$b['property_id']}|{$b['currency']}"];
    $m ??= ['id' => $b['property_id'], 'name' => $b['name'], 'currency' => $b['currency'], 'ym' => $ym, 'n' => 0, 'value' => 0, 'commission' => 0];
    $m['n']++;
    $m['value'] += to_cents($b['total']);
    $pl = $plans[(int)$b['property_id']] ?? [];
    if ($b['commission_rate_snapshot'] !== null && plan_takes_commission($pl, $b['source'])) $m['commission'] += percent_of(commission_base_cents($b, $pl), $b['commission_rate_snapshot']);
    unset($m);
}
$properties = rows('SELECT id, name FROM properties ORDER BY name');
$link = fn(int $n) => '/admin/bookings?' . http_build_query(array_filter(['property_id' => $pid ?: null, 'q' => $q ?: null, 'page' => $n > 1 ? $n : null]));

layout_start('All bookings', ['zone' => 'admin']);
page_head('All bookings', number_format($total) . ' bookings', '<a class="btn" href="/admin/payment-conflicts">Payment conflicts</a>');
?>
<form method="get" action="/admin/bookings" class="filters">
  <select name="property_id" aria-label="Property"><option value="">All properties</option>
    <?php foreach ($properties as $p): ?><option value="<?= (int)$p['id'] ?>"<?= $pid === (int)$p['id'] ? ' selected' : '' ?>><?= h($p['name']) ?></option><?php endforeach; ?></select>
  <input type="search" name="q" value="<?= h($q) ?>" placeholder="Reference, guest name or email" aria-label="Search">
  <button class="btn" type="submit">Filter</button>
</form>

<section class="card">
  <h2>Confirmed value per property per month</h2>
  <?php if (!$monthly): ?><p class="muted">No confirmed bookings in the last 12 months.</p><?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Month</th><th>Property</th><th class="num">Bookings</th><th class="num">Value</th><th class="num">Commission (estimate)</th></tr></thead>
    <tbody><?php foreach ($monthly as $m): ?><tr><td><?= h(date('M Y', strtotime($m['ym'] . '-01'))) ?></td><td><a href="/admin/properties/<?= (int)$m['id'] ?>"><?= h($m['name']) ?></a></td><td class="num"><?= (int)$m['n'] ?></td><td class="num"><?= h(money(from_cents($m['value']), $m['currency'])) ?></td><td class="num"><?= h(money(from_cents($m['commission']), $m['currency'])) ?></td></tr><?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</section>

<?php if ($list): ?>
<div class="table-wrap card"><table class="table">
  <thead><tr><th>Reference</th><th>Property</th><th>Guest</th><th>Stay</th><th>Status</th><th class="num">Total</th><th>Booked</th></tr></thead>
  <tbody><?php foreach ($list as $b): ?>
    <tr><td><b><?= h($b['reference']) ?></b><br><small class="muted"><?= h($b['source']) ?></small></td><td><?= h($b['property_name']) ?></td><td><?= h($b['guest_name']) ?></td>
      <td class="nowrap"><?= h(nice_date($b['check_in'])) ?> → <?= h(nice_date($b['check_out'])) ?></td><td><?= booking_status_badge($b) ?></td>
      <td class="num nowrap"><?= h(money($b['total'], $b['currency'])) ?></td><td class="small"><?= h(nice_datetime($b['created_at'])) ?></td></tr>
  <?php endforeach; ?></tbody>
</table></div>
<?php if ($pages > 1): ?><nav class="pager"><?php if ($page > 1): ?><a class="btn ghost" href="<?= h($link($page - 1)) ?>">Previous</a><?php endif; ?><span class="muted small">Page <?= $page ?> of <?= $pages ?></span><?php if ($page < $pages): ?><a class="btn ghost" href="<?= h($link($page + 1)) ?>">Next</a><?php endif; ?></nav><?php endif; ?>
<?php else: ?><div class="card empty"><p>No bookings found.</p></div><?php endif;
layout_end();
