<?php
declare(strict_types=1);

// Reports → Insights: booking pace, website conversion, direct against OTA, forecast (reports.view, feature advanced_analytics).
$pid = tenant_id();
$p = current_property();
$cur = $p['currency'];
$preset = query('range', 'this_month');
[$from, $to, $label] = report_range($p, $preset, query('from'), query('to'));
$pace = pace_report($p);
$fc = forecast_report($p);
$funnel = funnel_report($pid, $from, $to);
$trend = channel_trend($p);
$month = fn(string $m) => date('M Y', strtotime($m . '-01'));
$signed = fn(?int $n) => $n === null ? '<span class="muted">not known yet</span>' : ($n > 0 ? '+' : '') . $n;
layout_start('Insights', ['zone' => 'dashboard', 'active' => '/dashboard/reports']);
page_head('Insights', 'How bookings are coming in, and where from.', '<a class="btn ghost" href="/dashboard/reports">Reports</a>');
?>
<section class="card"><h2>Booking pace</h2>
  <p class="muted small">Room nights on the books for each month of stay<?= $pace['snapshot'] ? ', as of ' . h(nice_date($pace['snapshot'])) : '' ?>. Pace is saved every night from the day it was switched on, so comparisons appear after 7 days, 30 days and a year.</p>
  <?php if (!$pace['snapshot']): ?><p>No pace data yet. It is saved every night; come back tomorrow.</p><?php else: ?>
  <div class="table-wrap"><table class="table"><thead><tr><th>Stay month</th><th class="num">On the books</th><th class="num">Room revenue</th><th class="num">Last 7 days</th><th class="num">Last 30 days</th><th class="num">Same day last year</th></tr></thead><tbody>
  <?php foreach ($pace['months'] as $m => $r): ?><tr><td><?= h($month($m)) ?></td><td class="num"><?= (int)$r['nights'] ?></td><td class="num nowrap"><?= h(money(from_cents($r['revenue']), $cur)) ?></td>
    <td class="num"><?= $signed($r['pickup_7']) ?></td><td class="num"><?= $signed($r['pickup_30']) ?></td><td class="num"><?= $r['last_year'] === null ? '<span class="muted">not known yet</span>' : (int)$r['last_year'] ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>
</section>

<section class="card"><h2>Forecast</h2>
  <p class="muted small">Room nights on the books, plus what came in last year from this point to the end of the month. Shown only when last year's month had at least <?= FORECAST_MIN_NIGHTS ?> nights; with fewer, a forecast would mislead.</p>
  <div class="table-wrap"><table class="table"><thead><tr><th>Month</th><th class="num">On the books</th><th class="num">Expected</th><th class="num">Expected occupancy</th></tr></thead><tbody>
  <?php foreach ($fc as $m => $r): ?><tr><td><?= h($month($m)) ?></td><td class="num"><?= (int)$r['on_books'] ?></td><td class="num"><?= $r['expected'] === null ? '<span class="muted">not enough history</span>' : (int)$r['expected'] ?></td><td class="num"><?= $r['occupancy'] === null ? '—' : number_format($r['occupancy'], 0) . '%' ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>

<section class="card"><h2>Website conversion</h2>
  <form method="get" action="/dashboard/reports/insights" class="filters"><?= field('range', ['label' => 'Period', 'type' => 'select', 'options' => ['this_month' => 'This month', 'last_month' => 'Last month', 'this_year' => 'This year']], $preset) ?><button class="btn" type="submit">Show</button></form>
  <p class="muted small"><?= h($label) ?>. Visits by search engines and bots, previews and test bookings are not counted. Counting starts when Insights is switched on.</p>
  <?php $first = max(1, $funnel['searches']); ?>
  <div class="table-wrap"><table class="table"><thead><tr><th>Step</th><th class="num">Count</th><th class="num">Of searches</th></tr></thead><tbody>
  <?php foreach (FUNNEL_STEPS as $k => $l): ?><tr><td><?= h($l) ?></td><td class="num"><?= (int)$funnel[$k] ?></td><td class="num"><?= $funnel['searches'] ? number_format($funnel[$k] / $first * 100, 1) . '%' : '—' ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>

<section class="card"><h2>Direct and OTA</h2>
  <p class="muted small">By check-in month. Direct = your booking page and bookings your team entered. OTA income is only known for Airbnb or Booking.com reservations you turned into bookings; plain calendar blocks show nights only.</p>
  <div class="table-wrap"><table class="table"><thead><tr><th>Month</th><th class="num">Direct nights</th><th class="num">Direct revenue</th><th class="num">OTA nights (booked)</th><th class="num">OTA revenue (entered)</th><th class="num">OTA blocked nights</th></tr></thead><tbody>
  <?php foreach ($trend as $m => $r): ?><tr><td><?= h($month($m)) ?></td><td class="num"><?= (int)$r['direct_nights'] ?></td><td class="num nowrap"><?= h(money(from_cents($r['direct_revenue']), $cur)) ?></td>
    <td class="num"><?= (int)$r['ota_nights'] ?></td><td class="num nowrap"><?= h(money(from_cents($r['ota_revenue']), $cur)) ?></td><td class="num"><?= (int)$r['ota_blocked'] ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>
<?php layout_end();
