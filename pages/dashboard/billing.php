<?php
declare(strict_types=1);

// Property side of TDD billing: issued statements (drafts are not shown) and their lines. Owner + manager.
$p = current_property();
$pid = tenant_id();
if (isset($params['id'])) {
    $st = scoped_find('statements', (int)$params['id']);
    if (!$st || $st['status'] === 'draft') abort(404);
    if (!empty($params['pdf'])) {
        throw new Halt(200, statement_pdf($st, $p), ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="statement-' . $st['number'] . '.pdf"']);
    }
    $lines = statement_lines($st);
    layout_start('Statement ' . $st['number'], ['zone' => 'dashboard']);
    page_head('Statement ' . $st['number'], date('F Y', strtotime($st['period_month'] . '-01')), '<a class="btn ghost" href="/dashboard/billing">All statements</a> <a class="btn pri" href="/dashboard/billing/' . (int)$st['id'] . '/pdf">Download PDF</a>');
    ?>
<div class="stat-row">
  <div class="stat"><span>Status</span><b><?= statement_status_badge($st) ?></b></div>
  <div class="stat"><span>Monthly fee</span><b><?= h(money($st['monthly_fee'], $st['currency'])) ?></b></div>
  <div class="stat"><span>Commission</span><b><?= h(money($st['commission_amount'], $st['currency'])) ?></b></div>
  <div class="stat"><span>Adjustments</span><b><?= h(money($st['adjustments'], $st['currency'])) ?></b></div>
  <div class="stat"><span>Total due</span><b><?= h(money($st['total_due'], $st['currency'])) ?></b></div>
</div>
<p class="muted small"><?= $st['status'] === 'paid' ? 'Paid ' . h(nice_date($st['paid_at'])) . '. Thank you.' : 'Please pay by ' . h(nice_date($st['due_at'])) . ' by bank transfer, quoting ' . h($st['number']) . '.' ?></p>
<div class="table-wrap card"><table class="table">
  <thead><tr><th>Booking</th><th>Description</th><th class="num">Base</th><th class="num">Rate</th><th class="num">Amount</th></tr></thead>
  <tbody><?php foreach ($lines as $l): ?><tr><td><?= $l['booking_id'] ? '<a href="/dashboard/bookings/' . (int)$l['booking_id'] . '">' . h($l['reference']) . '</a>' : h(STATEMENT_LINE_KINDS[$l['kind']]) ?></td><td><?= h($l['description']) ?></td>
    <td class="num"><?= $l['kind'] === 'manual' ? '' : h(money($l['base'], $st['currency'])) ?></td><td class="num"><?= h(pct($l['rate'])) ?></td><td class="num"><?= h(money($l['amount'], $st['currency'])) ?></td></tr><?php endforeach; ?>
  <?php if (!$lines): ?><tr><td colspan="5" class="muted">No bookings with commission this month.</td></tr><?php endif; ?></tbody>
</table></div>
<?php
    layout_end();
    return;
}
$list = scoped_rows('statements', "status <> 'draft'", [], 'period_month DESC');
layout_start('TDD billing', ['zone' => 'dashboard']);
page_head('TDD billing', 'Your monthly statements from The Difference Digital. Guest payments always go straight to you.');
?>
<?php if (!$list): ?><div class="card empty"><p>No statements yet. They are issued at the start of each month.</p></div><?php else: ?>
<div class="table-wrap card"><table class="table">
  <thead><tr><th>Statement</th><th>Month</th><th>Status</th><th class="num">Total due</th><th>Due</th><th></th></tr></thead>
  <tbody><?php foreach ($list as $st): ?><tr><td><a href="/dashboard/billing/<?= (int)$st['id'] ?>"><b><?= h($st['number']) ?></b></a></td><td><?= h(date('F Y', strtotime($st['period_month'] . '-01'))) ?></td>
    <td><?= statement_status_badge($st) ?></td><td class="num"><?= h(money($st['total_due'], $st['currency'])) ?></td><td><?= h(nice_date($st['due_at'])) ?></td><td><a href="/dashboard/billing/<?= (int)$st['id'] ?>/pdf">PDF</a></td></tr><?php endforeach; ?></tbody>
</table></div>
<?php endif;
layout_end();
