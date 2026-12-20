<?php
declare(strict_types=1);

// Super admin: one statement — lines, adjustments (with reason), recalculate, issue, mark paid, void, PDF.
$st = row('SELECT * FROM statements WHERE id = ?', [(int)$params['id']]);
if (!$st) abort(404);
$p = row('SELECT * FROM properties WHERE id = ?', [$st['property_id']]);
$self = '/admin/billing/' . (int)$st['id'];
if (!empty($params['pdf'])) throw new Halt(200, statement_pdf($st, $p), ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="statement-' . ($st['number'] ?: 'draft-' . $st['id']) . '.pdf"']);

if (is_post()) {
    $uid = (int)current_user()['id'];
    switch (post('do')) {
        case 'adjust':
            $amount = post('amount');
            if (!preg_match('/^-?\d{1,10}(\.\d{1,2})?$/', $amount) || to_cents($amount) === 0) { flash('Enter an amount, e.g. -2500 for a credit.', 'err'); break; }
            if (mb_strlen(post('reason')) < 3) { flash('Enter a reason.', 'err'); break; }
            if ($st['status'] === 'draft') { add_statement_adjustment($st, from_cents(to_cents($amount)), post('reason'), $uid); flash('Adjustment added.'); }
            break;
        case 'remove_line':
            if ($st['status'] === 'draft') { remove_statement_adjustment($st, (int)post('line')); flash('Adjustment removed.'); }
            break;
        case 'refresh':
            try { generate_statement($p, $st['period_month']); flash('Recalculated.'); }
            catch (RuntimeException $e) { flash($e instanceof PDOException ? 'This statement could not be recalculated.' : $e->getMessage(), 'err'); }
            break;
        case 'replace': // a voided statement → a new draft for the same month
            if ($st['status'] !== 'void') break;
            try { $new = generate_statement($p, $st['period_month'], true); }
            catch (RuntimeException $e) { flash($e instanceof PDOException ? 'The new statement could not be created.' : $e->getMessage(), 'err'); break; }
            if (!$new) { flash('Give this property a plan first.', 'err'); break; }
            flash('This is the live statement for that month. Check it, add any manual adjustments again, then issue it.');
            redirect('/admin/billing/' . (int)$new['id']);
        case 'issue':
            issue_statement($st);
            flash('Statement issued and emailed to the owner.');
            break;
        case 'paid':
            if (post('reference') === '') { flash('Enter the bank transfer reference.', 'err'); break; }
            mark_statement_paid($st, post('reference'));
            flash('Marked as paid.');
            break;
        case 'payment':
            $amount = post('amount');
            if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount)) { flash('Enter the amount received.', 'err'); break; }
            [$st2, $err] = record_statement_payment($st, $amount, post('reference'), post('paid_on'), $uid);
            $err ? flash($err, 'err') : flash($st2['status'] === 'paid' ? 'Payment saved. The statement is fully paid.' : 'Payment saved.');
            break;
        case 'void':
            if (post('reason') === '') { flash('Enter a reason.', 'err'); break; }
            try { void_statement($st, post('reason')); } catch (RuntimeException $e) { if ($e instanceof PDOException) throw $e; flash($e->getMessage(), 'err'); break; }
            flash('Statement voided. To bill this month again, create a new statement below.');
            break;
    }
    redirect($self);
}
$lines = statement_lines($st);
$plan = json_decode((string)$st['plan_snapshot'], true) ?: [];
$cur = $st['currency'];
$bal = statement_balance($st);
$paidList = statement_payments($st);

layout_start('Statement', ['zone' => 'admin']);
page_head($st['number'] ?: 'Draft statement', $p['name'] . ' · ' . date('F Y', strtotime($st['period_month'] . '-01')) . ' · plan ' . ($plan['name'] ?? '—'),
    '<a class="btn ghost" href="/admin/billing">All statements</a> <a class="btn" href="' . h($self) . '/pdf">PDF</a>');
$form = fn(string $do, string $inner, string $label, string $cls = '', string $confirm = '') => '<form method="post" action="' . h($self) . '" class="inline-form wrap"' . ($confirm ? ' data-confirm="' . h($confirm) . '"' : '') . '>' . csrf_field()
    . '<input type="hidden" name="do" value="' . h($do) . '">' . $inner . '<button class="btn ' . h($cls) . '" type="submit">' . h($label) . '</button></form>';
?>
<div class="stat-row">
  <div class="stat"><span>Status</span><b><?= statement_status_badge($st) ?></b></div>
  <div class="stat"><span>Monthly fee</span><b><?= h(money($st['monthly_fee'], $cur)) ?></b></div>
  <div class="stat"><span>Commission</span><b><?= h(money($st['commission_amount'], $cur)) ?></b><small class="muted">on <?= h(money($st['commission_base'], $cur)) ?> (<?= h(($plan['commission_base'] ?? 'excl_tax') === 'incl_tax' ? 'incl. taxes' : 'excl. taxes') ?>)</small></div>
  <div class="stat"><span>Adjustments</span><b><?= h(money($st['adjustments'], $cur)) ?></b></div>
  <div class="stat"><span>Total due</span><b><?= h(money($st['total_due'], $cur)) ?></b><?= $st['due_at'] ? '<small class="muted">due ' . h(nice_date($st['due_at'])) . '</small>' : '' ?></div>
</div>
<section class="card"><h2>Actions</h2>
<?php if ($st['status'] === 'draft'): ?>
  <?= $form('refresh', '', 'Recalculate', 'ghost') ?>
  <?= $form('adjust', '<input name="amount" placeholder="Amount, e.g. -2500" aria-label="Amount"><input name="reason" placeholder="Reason" aria-label="Reason" maxlength="255">', 'Add adjustment') ?>
  <?= $form('issue', '', 'Issue and email to owner', 'pri', 'Issue this statement? It gets a number and can no longer be changed.') ?>
<?php elseif ($st['status'] === 'issued'): ?>
  <?php if ($bal['left'] > 0): ?><p>Left to pay: <b><?= h(money(from_cents($bal['left']), $cur)) ?></b><?= $bal['disputed'] ? ' · ' . h(money(from_cents($bal['disputed']), $cur)) . ' of this is in dispute' : '' ?></p>
  <?= $form('payment', '<input name="amount" value="' . h(from_cents($bal['left'])) . '" inputmode="decimal" aria-label="Amount received"><input type="date" name="paid_on" value="' . h(date('Y-m-d')) . '" max="' . h(date('Y-m-d')) . '" aria-label="Date received"><input name="reference" placeholder="Bank transfer reference" aria-label="Reference" maxlength="100">', 'Save payment', 'pri') ?>
  <?php else: ?><p class="small">Nothing to collect. If this is a credit, also add it to the property's next draft as an adjustment, because it doesn't carry over by itself.</p><?= $form('paid', '<input name="reference" placeholder="Note" aria-label="Reference" maxlength="100">', 'Close as settled', 'pri') ?><?php endif; ?>
<?php endif; ?>
<?php if ($st['status'] === 'void'): $live = statement_for_month((int)$p['id'], $st['period_month']); ?>
  <?php if ($live['status'] === 'void'): ?><p class="small muted">Nothing is billed for this month until you create a new statement.</p><?= $form('replace', '', 'Create a new statement', 'pri') ?>
  <?php else: ?><p class="small">Replaced by <a href="/admin/billing/<?= (int)$live['id'] ?>"><?= h($live['number'] ?: 'draft #' . $live['id']) ?></a>.</p><?php endif; ?>
<?php endif; ?>
<?php if (in_array($st['status'], ['draft', 'issued'], true)): ?>
  <details class="policy"><summary>Void this statement</summary><?= $form('void', '<input name="reason" placeholder="Reason" aria-label="Reason" maxlength="200">', 'Void', 'danger', 'Void this statement?') ?></details>
<?php endif; ?>
<?php if ($st['payment_reference']): ?><p class="small">Paid <?= h(nice_date($st['paid_at'])) ?> · ref <?= h($st['payment_reference']) ?></p><?php endif; ?>
<?php if ($paidList): ?><ul class="feed"><?php foreach ($paidList as $x): ?><li><b><?= h(money($x['amount'], $cur)) ?></b> <span class="muted">· <?= h(nice_date($x['paid_on'])) ?> · <?= h($x['reference']) ?></span></li><?php endforeach; ?></ul><?php endif; ?>
<?php if ($st['notes']): ?><p class="small muted"><?= nl2br(h($st['notes'])) ?></p><?php endif; ?>
</section>
<div class="table-wrap card"><table class="table">
  <thead><tr><th>Type</th><th>Booking</th><th>Description</th><th class="num">Base</th><th class="num">Rate</th><th class="num">Amount</th><th></th></tr></thead>
  <tbody><?php foreach ($lines as $l): ?><tr><td><?= h(STATEMENT_LINE_KINDS[$l['kind']]) ?></td><td><?= h($l['reference']) ?></td><td><?= h($l['description']) ?></td>
    <td class="num"><?= in_array($l['kind'], ['manual', 'dispute'], true) ? '' : h(money($l['base'], $cur)) ?></td><td class="num"><?= h(pct($l['rate'])) ?></td><td class="num"><?= h(money($l['amount'], $cur)) ?></td>
    <td><?= $l['kind'] === 'manual' && $st['status'] === 'draft' ? $form('remove_line', '<input type="hidden" name="line" value="' . (int)$l['id'] . '">', 'Remove', 'ghost') : '' ?></td></tr><?php endforeach; ?>
  <?php if (!$lines): ?><tr><td colspan="7" class="muted">No commission lines.</td></tr><?php endif; ?></tbody>
</table></div>
<?php
layout_end();
