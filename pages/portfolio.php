<?php
declare(strict_types=1);

// Combined report for everyone on several properties. Only properties where this user's role can see reports.
// Totals are per currency: amounts in different currencies are never added together.
$u = current_user();
$orgs = rows('SELECT DISTINCT o.id, o.name FROM organisations o JOIN properties p ON p.organisation_id = o.id JOIN property_users pu ON pu.property_id = p.id WHERE pu.user_id = ? ORDER BY o.name', [$u['id']]);
$org = (int)query('org') ?: null;
if ($org !== null && !in_array($org, array_map(fn($o) => (int)$o['id'], $orgs), true)) $org = null;
$props = portfolio_properties($u, $org);
if (!$props) abort(404);

$preset = query('range', 'this_month');
[$from, $to, $label] = report_range($props[0], $preset, query('from'), query('to'));
$r = portfolio_report($props, $from, $to);
layout_start('All properties');
?>
<div class="card">
  <p class="eyebrow"><?= BRAND ?></p>
  <h1>All your properties</h1>
  <p class="muted"><?= h($label) ?> · <?= h(nice_date($from)) ?> – <?= h(nice_date($to)) ?>. Only properties where you can see reports. Money is totalled per currency.</p>
  <form method="get" action="/account/portfolio" class="filters">
    <?= field('range', ['label' => 'Period', 'type' => 'select', 'options' => ['this_month' => 'This month', 'last_month' => 'Last month', 'next_30' => 'Next 30 days', 'this_year' => 'This year', 'last_year' => 'Last year']], $preset) ?>
    <?php if ($orgs): ?><?= field('org', ['label' => 'Group', 'type' => 'select', 'options' => ['' => 'All'] + array_column($orgs, 'name', 'id')], (string)$org) ?><?php endif; ?>
    <button class="btn" type="submit">Show</button></form>
  <div class="table-wrap"><table class="table"><thead><tr><th>Property</th><th class="num">Occupancy</th><th class="num">Room nights</th><th class="num">ADR</th><th class="num">Room revenue</th><th class="num">Total</th><th class="num">Bookings</th></tr></thead><tbody>
  <?php foreach ($r['rows'] as $x): $k = $x['kpi']; $c = $x['currency']; ?><tr><td><b><?= h($x['property']['name']) ?></b></td><td class="num"><?= number_format($k['occupancy'], 0) ?>%</td><td class="num"><?= (int)$k['room_nights_sold'] ?></td>
    <td class="num nowrap"><?= h(money(cents_out($k['adr']), $c)) ?></td><td class="num nowrap"><?= h(money(cents_out($k['room_revenue']), $c)) ?></td><td class="num nowrap"><?= h(money(cents_out($k['total']), $c)) ?></td><td class="num"><?= (int)$k['bookings'] ?></td></tr><?php endforeach; ?>
  </tbody>
  <tfoot><?php foreach ($r['totals'] as $c => $t): ?><tr><th>Total in <?= h($c) ?> (<?= (int)$t['properties'] ?>)</th><th class="num"><?= $t['available'] ? number_format($t['occupied'] / $t['available'] * 100, 0) . '%' : '—' ?></th><th class="num"><?= (int)$t['sold'] ?></th>
    <th class="num nowrap"><?= $t['sold'] ? h(money(cents_out($t['room_revenue'] / $t['sold']), $c)) : '—' ?></th><th class="num nowrap"><?= h(money(cents_out($t['room_revenue']), $c)) ?></th><th class="num nowrap"><?= h(money(cents_out($t['total']), $c)) ?></th><th class="num"><?= (int)$t['bookings'] ?></th></tr><?php endforeach; ?></tfoot>
  </table></div>
</div>
<?php layout_end();
