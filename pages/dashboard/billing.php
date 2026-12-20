<?php
declare(strict_types=1);

// Property side of billing: issued statements (drafts are not shown) and their lines. Owner + manager.
$p = current_property();
$pid = tenant_id();
if (isset($params['id'])) {
    $st = scoped_find('statements', (int)$params['id']);
    if (!$st || $st['status'] === 'draft') abort(404);
    if (!empty($params['pdf'])) {
        throw new Halt(200, statement_pdf($st, $p), ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="statement-' . $st['number'] . '.pdf"']);
    }
    $lines = statement_lines($st);
    $bal = statement_balance($st);
    $paidList = statement_payments($st);
    $ask = feature_on('commission_disputes', $pid);
    $disputes = $ask ? array_column(scoped_rows('commission_disputes', 'statement_id = ?', [$st['id']]), null, 'statement_line_id') : [];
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
<p class="muted small"><?= $st['status'] === 'paid' ? 'Paid ' . h(nice_date($st['paid_at'])) . '. Thank you.' : ($st['status'] === 'void' ? 'This statement was cancelled. There is nothing to pay.' : 'Please pay by ' . h(nice_date($st['due_at'])) . ' by bank transfer to The Difference Digital, quoting ' . h($st['number']) . '.') ?></p>
<?php if ($st['status'] === 'issued' && ($bal['paid'] || $bal['disputed'])): ?><div class="flash info">To pay now: <b><?= h(money(from_cents($bal['due_now']), $st['currency'])) ?></b>.<?= $bal['paid'] ? ' Received so far: ' . h(money(from_cents($bal['paid']), $st['currency'])) . '.' : '' ?><?= $bal['disputed'] ? ' Being checked: ' . h(money(from_cents($bal['disputed']), $st['currency'])) . '.' : '' ?></div><?php endif; ?>
<div class="table-wrap card"><table class="table">
  <thead><tr><th>Booking</th><th>Description</th><th class="num">Base</th><th class="num">Rate</th><th class="num">Amount</th><?= $ask ? '<th></th>' : '' ?></tr></thead>
  <tbody><?php foreach ($lines as $l): $dis = $disputes[$l['id']] ?? null; ?><tr><td><?= $l['booking_id'] ? '<a href="/dashboard/bookings/' . (int)$l['booking_id'] . '">' . h($l['reference']) . '</a>' : h(STATEMENT_LINE_KINDS[$l['kind']]) ?></td><td><?= h($l['description']) ?></td>
    <td class="num"><?= in_array($l['kind'], ['manual', 'dispute'], true) ? '' : h(money($l['base'], $st['currency'])) ?></td><td class="num"><?= h(pct($l['rate'])) ?></td><td class="num"><?= h(money($l['amount'], $st['currency'])) ?></td>
    <?php if ($ask): ?><td><?php if ($dis): ?><a href="/dashboard/billing/<?= (int)$st['id'] ?>/lines/<?= (int)$l['id'] ?>"><?= dispute_badge($dis) ?></a><?php elseif (line_can_be_disputed($st, $l)): ?><a class="small" href="/dashboard/billing/<?= (int)$st['id'] ?>/lines/<?= (int)$l['id'] ?>">Question this</a><?php endif; ?></td><?php endif; ?></tr><?php endforeach; ?>
  <?php if (!$lines): ?><tr><td colspan="<?= $ask ? 6 : 5 ?>" class="muted">No bookings with commission this month.</td></tr><?php endif; ?></tbody>
</table></div>
<?php if ($paidList): ?><section class="card"><h2>Payments received</h2><ul class="feed"><?php foreach ($paidList as $x): ?><li><b><?= h(money($x['amount'], $st['currency'])) ?></b> <span class="muted">· <?= h(nice_date($x['paid_on'])) ?> · <?= h($x['reference']) ?></span></li><?php endforeach; ?></ul></section><?php endif; ?>
<?php
    layout_end();
    return;
}
$list = scoped_rows('statements', "status <> 'draft'", [], 'period_month DESC');
layout_start(BRAND . ' billing', ['zone' => 'dashboard']);
page_head(BRAND . ' billing', 'Your monthly statements from The Difference Digital, which runs ' . BRAND . '. Guest payments always go straight to you.');
?>
<?php if (!$list): ?><div class="card empty"><p>No statements yet. They are issued at the start of each month.</p></div><?php else: ?>
<div class="table-wrap card"><table class="table">
  <thead><tr><th>Statement</th><th>Month</th><th>Status</th><th class="num">Total due</th><th>Due</th><th></th></tr></thead>
  <tbody><?php foreach ($list as $st): ?><tr><td><a href="/dashboard/billing/<?= (int)$st['id'] ?>"><b><?= h($st['number']) ?></b></a></td><td><?= h(date('F Y', strtotime($st['period_month'] . '-01'))) ?></td>
    <td><?= statement_status_badge($st) ?></td><td class="num"><?= h(money($st['total_due'], $st['currency'])) ?></td><td><?= h(nice_date($st['due_at'])) ?></td><td><a href="/dashboard/billing/<?= (int)$st['id'] ?>/pdf">PDF</a></td></tr><?php endforeach; ?></tbody>
</table></div>
<?php endif;
layout_end();
