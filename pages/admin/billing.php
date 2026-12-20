<?php
declare(strict_types=1);

// Super admin → Billing: platform totals, statements list, generate a month, suspension setting.
if (is_post()) {
    if (post('do') === 'generate') {
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', post('month')) ? post('month') : '';
        if (!$month || $month >= date('Y-m')) { flash('Choose a finished month.', 'err'); redirect('/admin/billing'); }
        $n = generate_all_statements($month);
        log_activity('statements.generated', ['meta' => ['period' => $month, 'count' => $n]]);
        flash("Drafts created or refreshed for $n properties ($month).");
    } elseif (post('do') === 'settings') {
        set_platform_setting('suspend_overdue_booking_pages', post('suspend') === '1' ? '1' : '0');
        log_activity('platform.setting_changed', ['meta' => ['suspend_overdue_booking_pages' => post('suspend') === '1']]);
        flash('Setting saved.');
    }
    redirect('/admin/billing');
}

$status = array_key_exists(query('status'), STATEMENT_STATUSES) || query('status') === 'overdue' ? query('status') : '';
$month = preg_match('/^\d{4}-\d{2}$/', query('month')) ? query('month') : '';
$where = ['1 = 1'];
$args = [];
if ($status === 'overdue') { $where[] = "s.status = 'issued' AND s.due_at < ?"; $args[] = now(); }
elseif ($status) { $where[] = 's.status = ?'; $args[] = $status; }
if ($month) { $where[] = 's.period_month = ?'; $args[] = $month; }
$list = rows('SELECT s.*, p.name AS property_name FROM statements s JOIN properties p ON p.id = s.property_id WHERE ' . implode(' AND ', $where) . ' ORDER BY s.period_month DESC, p.name LIMIT 300', $args);
$yearStart = date('Y-01-01 00:00:00');
$value = rows("SELECT currency, SUM(total) AS v, COUNT(*) AS n FROM bookings WHERE status IN ('confirmed','checked_in','checked_out') AND confirmed_at >= ? AND is_test = 0 AND property_id NOT IN (SELECT id FROM properties WHERE is_demo = 1) GROUP BY currency", [$yearStart]);
// One line per currency: different currencies are never added together.
$due = rows("SELECT currency, COUNT(*) AS n, SUM(total_due - (SELECT COALESCE(SUM(sp.amount), 0) FROM statement_payments sp WHERE sp.property_id = statements.property_id AND sp.statement_id = statements.id)) AS v, SUM(due_at < ?) AS overdue FROM statements WHERE status = 'issued' GROUP BY currency ORDER BY currency", [now()]);
$paid = rows('SELECT s.currency, COUNT(DISTINCT s.id) AS n, SUM(sp.amount) AS v FROM statement_payments sp JOIN statements s ON s.id = sp.statement_id AND s.property_id = sp.property_id WHERE sp.paid_on >= ? GROUP BY s.currency ORDER BY s.currency', [substr($yearStart, 0, 10)]);
$sums = fn(array $l) => $l ? implode('<br>', array_map(fn($x) => (int)$x['n'] . ' · ' . h(money($x['v'], $x['currency'])), $l)) : '—';
$overdue = (int)array_sum(array_column($due, 'overdue'));
$perPlan = rows("SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(s.plan_snapshot, '$.name')), 'No plan') AS plan, s.currency, COUNT(*) AS n, SUM(s.total_due) AS v
    FROM statements s WHERE s.status IN ('issued','paid') AND s.period_month >= ? GROUP BY plan, s.currency ORDER BY v DESC", [date('Y') . '-01']);

layout_start('Billing', ['zone' => 'admin']);
page_head('Billing', 'Monthly statements to properties. Drafts are made on the 1st for the month before; review, adjust and issue them here.');
?>
<div class="stat-row">
  <div class="stat"><span>Booking value this year</span><b><?= $value ? implode('<br>', array_map(fn($v) => h(money($v['v'], $v['currency'])), $value)) : '—' ?></b></div>
  <div class="stat"><span>Statements due</span><b><?= $sums($due) ?></b><?= $overdue ? badge($overdue . ' overdue', 'err') : '' ?></div>
  <div class="stat"><span>Paid this year</span><b><?= $sums($paid) ?></b></div>
</div>
<div class="g-grid">
  <section class="card"><h2>Revenue per plan (this year)</h2>
    <?php if (!$perPlan): ?><p class="muted">No issued statements yet.</p><?php else: ?><table class="table"><thead><tr><th>Plan</th><th class="num">Statements</th><th class="num">Billed</th></tr></thead><tbody>
    <?php foreach ($perPlan as $x): ?><tr><td><?= h($x['plan']) ?></td><td class="num"><?= (int)$x['n'] ?></td><td class="num"><?= h(money($x['v'], $x['currency'])) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
  </section>
  <section class="card"><h2>Generate drafts</h2>
    <form method="post" action="/admin/billing" class="inline-form"><?= csrf_field() ?><input type="hidden" name="do" value="generate">
      <input type="month" name="month" value="<?= h(date('Y-m', strtotime(date('Y-m-01') . ' -1 month'))) ?>" max="<?= h(date('Y-m', strtotime(date('Y-m-01') . ' -1 month'))) ?>" aria-label="Month"><button class="btn" type="submit">Create / refresh drafts</button></form>
    <p class="muted small">Safe to repeat: issued statements never change; drafts are recalculated.</p>
    <form method="post" action="/admin/billing" class="form"><?= csrf_field() ?><input type="hidden" name="do" value="settings">
      <div class="field check"><label><input type="checkbox" name="suspend" value="1"<?= platform_setting('suspend_overdue_booking_pages') === '1' ? ' checked' : '' ?>> Close booking pages of properties with a statement more than 30 days overdue</label>
        <small class="muted">Off: they only see a warning banner in their dashboard.</small></div>
      <button class="btn ghost" type="submit">Save</button></form>
  </section>
</div>
<form method="get" action="/admin/billing" class="filters">
  <select name="status" aria-label="Status"><option value="">Any status</option><?php foreach (STATEMENT_STATUSES + ['overdue' => 'Overdue'] as $k => $l): ?><option value="<?= h($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select>
  <input type="month" name="month" value="<?= h($month) ?>" aria-label="Month"><button class="btn" type="submit">Filter</button>
</form>
<?php if (!$list): ?><div class="card empty"><p>No statements.</p></div><?php else: ?>
<div class="table-wrap card"><table class="table">
  <thead><tr><th>Statement</th><th>Property</th><th>Month</th><th>Status</th><th class="num">Fee</th><th class="num">Commission</th><th class="num">Adj.</th><th class="num">Total</th></tr></thead>
  <tbody><?php foreach ($list as $st): ?><tr><td><a href="/admin/billing/<?= (int)$st['id'] ?>"><b><?= h($st['number'] ?: 'Draft #' . $st['id']) ?></b></a></td><td><?= h($st['property_name']) ?></td><td><?= h($st['period_month']) ?></td>
    <td><?= statement_status_badge($st) ?></td><td class="num"><?= h(money($st['monthly_fee'], $st['currency'])) ?></td><td class="num"><?= h(money($st['commission_amount'], $st['currency'])) ?></td><td class="num"><?= h(money($st['adjustments'], $st['currency'])) ?></td><td class="num"><b><?= h(money($st['total_due'], $st['currency'])) ?></b></td></tr><?php endforeach; ?></tbody>
</table></div>
<?php endif;
layout_end();
