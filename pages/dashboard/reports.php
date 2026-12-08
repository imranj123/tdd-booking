<?php
declare(strict_types=1);

// Reports (owner + manager). ?preset=this_month|last_month|this_year|last_year|next_30|custom &from&to &mode=stay|booking
// &compare=previous|year &export=csv|pdf &section=overview|source|...
$p = current_property();
$preset = query('preset', 'this_month');
[$from, $to, $label] = report_range($p, $preset, query('from'), query('to'));
$mode = isset(REPORT_MODES[query('mode')]) ? query('mode') : 'stay';
$compare = in_array(query('compare'), ['previous', 'year'], true) ? query('compare') : '';
$r = report_data($p, $from, $to, $mode);
$cur = $r['currency'];

$export = query('export');
if (in_array($export, ['csv', 'pdf'], true)) {
    $section = isset(REPORT_SECTIONS[query('section')]) ? query('section') : 'overview';
    $name = 'report-' . $p['slug'] . '-' . $section . '-' . $from . '-to-' . $to;
    log_activity('report.exported', ['property_id' => (int)$p['id'], 'meta' => ['section' => $section, 'format' => $export, 'from' => $from, 'to' => $to, 'mode' => $mode]]);
    if ($export === 'csv') {
        [$hd, $rows] = report_section($r, $section);
        throw new Halt(200, csv_string($hd, $rows), ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="' . $name . '.csv"']);
    }
    $blocks = [];
    foreach ($section === 'overview' ? array_keys(REPORT_SECTIONS) : [$section] as $s) if ($s !== 'daily') { [$hd, $rows] = report_section($r, $s); $blocks[] = [REPORT_SECTIONS[$s], $hd, $rows]; }
    throw new Halt(200, table_pdf($p['name'] . ' — report', $label . ' (' . nice_date($from) . ' – ' . nice_date($to) . ') · ' . REPORT_MODES[$mode], $blocks, safe_color($p['primary_color'])),
        ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="' . $name . '.pdf"']);
}

$cmp = null;
if ($compare && ($cr = compare_range($from, $to, $compare))) $cmp = report_data($p, $cr[0], $cr[1], $mode);
$state = array_filter(['preset' => $preset, 'from' => $preset === 'custom' ? $from : null, 'to' => $preset === 'custom' ? $to : null, 'mode' => $mode, 'compare' => $compare]);
$exp = fn(string $fmt, string $section) => '/dashboard/reports?' . http_build_query($state + ['export' => $fmt, 'section' => $section]);
$links = fn(string $section) => '<span class="small"><a href="' . h($exp('csv', $section)) . '">CSV</a> · <a href="' . h($exp('pdf', $section)) . '">PDF</a></span>';
$money = fn(float $c) => money(cents_out($c), $cur);

// Bars: occupancy by day (≤ 62 days) or month, revenue by month, revenue by room type.
$occ = [];
if (count($r['daily']) <= 62) foreach ($r['daily'] as $d => $v) $occ[date('j M', strtotime($d))] = $v['avail'] ? $v['sold'] / $v['avail'] * 100 : 0;
else { $agg = []; foreach ($r['daily'] as $d => $v) { $m = substr($d, 0, 7); $agg[$m]['a'] = ($agg[$m]['a'] ?? 0) + $v['avail']; $agg[$m]['s'] = ($agg[$m]['s'] ?? 0) + $v['sold']; }
    foreach ($agg as $m => $v) $occ[date('M y', strtotime($m . '-01'))] = $v['a'] ? $v['s'] / $v['a'] * 100 : 0; }
$revMonth = [];
foreach ($r['months'] as $m => $v) $revMonth[date('M y', strtotime($m . '-01'))] = $v['total'];
$revType = [];
foreach ($r['by']['room_type'] as $t => $v) $revType[$r['types'][$t]['name'] ?? '#' . $t] = $v['value'];
$bars = function (array $data, callable $fmt, bool $pct = false): void {
    if (!$data || !array_filter($data)) { echo '<p class="muted small">Nothing in this period.</p>'; return; }
    $max = $pct ? 100 : max($data);
    echo '<div class="bars" role="list">';
    foreach ($data as $k => $v) echo '<div class="bar" role="listitem" title="' . h($k . ': ' . $fmt($v)) . '"><span style="height:' . max(1, (int)round($v / max(0.0001, $max) * 100)) . '%"></span><small>' . h((string)$k) . '</small></div>';
    echo '</div>';
};
$table = function (string $section) use ($r): void {
    [$hd, $rows] = report_section($r, $section);
    echo '<div class="table-wrap"><table class="table"><thead><tr>';
    foreach ($hd as $i => $c) echo '<th' . ($i ? ' class="num"' : '') . '>' . h($c) . '</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) { echo '<tr>'; foreach (array_values($row) as $i => $c) echo '<td' . ($i ? ' class="num"' : '') . '>' . h((string)$c) . '</td>'; echo '</tr>'; }
    if (!$rows) echo '<tr><td colspan="' . count($hd) . '" class="muted">Nothing in this period.</td></tr>';
    echo '</tbody></table></div>';
};

layout_start('Reports', ['zone' => 'dashboard']);
page_head('Reports', $label . ' · ' . nice_date($from) . ' – ' . nice_date($to), '<a class="btn" href="' . h($exp('pdf', 'overview')) . '">Download PDF</a>');
?>
<form method="get" action="/dashboard/reports" class="filters card">
  <select name="preset" aria-label="Period"><?php foreach (['this_month' => 'This month', 'last_month' => 'Last month', 'next_30' => 'Next 30 days', 'this_year' => 'This year', 'last_year' => 'Last year', 'custom' => 'Custom dates'] as $k => $l): ?><option value="<?= h($k) ?>"<?= $preset === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select>
  <label class="small">From <input type="date" name="from" value="<?= h($from) ?>"></label>
  <label class="small">to <input type="date" name="to" value="<?= h($to) ?>"></label>
  <select name="mode" aria-label="Revenue by"><?php foreach (REPORT_MODES as $k => $l): ?><option value="<?= h($k) ?>"<?= $mode === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select>
  <select name="compare" aria-label="Compare"><option value="">No comparison</option><option value="previous"<?= $compare === 'previous' ? ' selected' : '' ?>>vs previous period</option><option value="year"<?= $compare === 'year' ? ' selected' : '' ?>>vs same period last year</option></select>
  <button class="btn pri" type="submit">Show</button>
  <span class="muted small">Custom dates are used when the period is “Custom dates”.</span>
</form>

<div class="kpi-grid">
<?php foreach (REPORT_KPIS as $key => [$lbl, $kind]):
    $v = $r['kpi'][$key];
    $delta = null;
    if ($cmp) { $o = $cmp['kpi'][$key]; $delta = $o != 0 ? ($v - $o) / abs($o) * 100 : null; } ?>
  <div class="kpi"><span><?= h($lbl) ?></span><b><?= h(kpi_text($v, $kind, $cur)) ?></b>
    <?php if ($cmp): ?><small class="<?= $delta === null ? 'muted' : ($delta >= 0 ? 'up' : 'down') ?>"><?= $delta === null ? 'was ' . h(kpi_text($cmp['kpi'][$key], $kind, $cur)) : ($delta >= 0 ? '▲ ' : '▼ ') . number_format(abs($delta), 1) . '% (was ' . h(kpi_text($cmp['kpi'][$key], $kind, $cur)) . ')' ?></small><?php endif; ?></div>
<?php endforeach; ?>
</div>
<p class="muted small">Occupancy = room nights sold ÷ available (active units minus maintenance<?= $p['report_exclude_owner_blocks'] ? ' and owner blocks' : '' ?>). ADR = room revenue ÷ room nights sold. RevPAR = room revenue ÷ available room nights. Room revenue is before service charge and VAT. <?= $mode === 'stay' ? 'Revenue is counted on each night stayed.' : 'Revenue is counted on the day the booking was made.' ?> <?= $r['kpi']['room_nights_available'] ?> room nights available.</p>

<div class="g-grid">
  <section class="card"><div class="card-head"><h2>Occupancy</h2><?= $links('daily') ?></div><?php $bars($occ, fn($v) => number_format($v, 1) . '%', true); ?></section>
  <section class="card"><div class="card-head"><h2>Revenue by month</h2><?= $links('tax') ?></div><?php $bars($revMonth, $money); ?></section>
</div>
<section class="card"><div class="card-head"><h2>Revenue by room type</h2><?= $links('room_type') ?></div><?php $bars($revType, $money); ?><?php $table('room_type'); ?></section>
<div class="g-grid">
  <section class="card"><div class="card-head"><h2>By source</h2><?= $links('source') ?></div><?php $table('source'); ?></section>
  <section class="card"><div class="card-head"><h2>By payment status</h2><?= $links('payment_status') ?></div><?php $table('payment_status'); ?></section>
</div>
<div class="g-grid">
  <section class="card"><div class="card-head"><h2>By guest country</h2><?= $links('country') ?></div><?php $table('country'); ?></section>
  <section class="card"><div class="card-head"><h2>Payments received</h2><?= $links('payments') ?></div><p class="muted small">Money received in this period (by payment date), online or recorded at the property.</p><?php $table('payments'); ?></section>
</div>
<section class="card"><div class="card-head"><h2>Tax report</h2><?= $links('tax') ?></div><?php $table('tax'); ?></section>
<?php
layout_end();
