<?php
declare(strict_types=1);

// One line of an issued statement: question it, talk about it, see the answer. Owner + manager.
$pid = tenant_id();
$st = scoped_find('statements', (int)$params['id']);
$line = scoped_find('statement_lines', (int)$params['line']);
if (!$st || $st['status'] === 'draft' || !$line || (int)$line['statement_id'] !== (int)$st['id']) abort(404);
$d = scoped_rows('commission_disputes', 'statement_line_id = ?', [$line['id']])[0] ?? null;
$can = line_can_be_disputed($st, $line);
if (!$d && !$can) abort(404);
$self = '/dashboard/billing/' . (int)$st['id'] . '/lines/' . (int)$line['id'];
$uid = (int)current_user()['id'];
$err = null;

if (is_post()) {
    $do = post('do');
    if ($do === 'open' && !$d) {
        [, $err] = open_dispute($st, $line, post('reason'), post('body'), $uid);
        if (!$err) { flash('Sent. You will get an email when there is an answer.'); redirect($self); }
    } elseif ($do === 'message' && $d) {
        $err = add_dispute_message($d, post('body'), $uid, false);
        if (!$err) { flash('Sent.'); redirect($self); }
    } elseif ($do === 'withdraw' && $d) {
        if (withdraw_dispute($d)) flash('Dispute closed.');
        redirect($self);
    } else redirect($self);
}

layout_start('Question a charge', ['zone' => 'dashboard', 'active' => '/dashboard/billing']);
page_head('Question a charge', 'Statement ' . $st['number'], '<a class="btn ghost" href="/dashboard/billing/' . (int)$st['id'] . '">Back to statement</a>');
if ($err) echo '<div class="flash err" role="alert">' . h($err) . '</div>';
?>
<section class="card">
  <div class="card-head"><h2><?= h($line['reference'] ?: STATEMENT_LINE_KINDS[$line['kind']]) ?></h2><?= $d ? dispute_badge($d) : '' ?></div>
  <p><?= h($line['description']) ?></p>
  <p><b><?= h(money($line['amount'], $st['currency'])) ?></b><?= $line['rate'] !== null ? ' <span class="muted">(' . h(pct($line['rate'])) . ' of ' . h(money($line['base'], $st['currency'])) . ')</span>' : '' ?></p>
</section>
<?php if (!$d): ?>
<form method="post" action="<?= h($self) ?>" class="card form"><?= csrf_field() ?><input type="hidden" name="do" value="open">
  <?= field('reason', ['label' => 'What is wrong?', 'type' => 'select', 'required' => true, 'options' => DISPUTE_REASONS], post('reason')) ?>
  <?= field('body', ['label' => 'Explain', 'type' => 'textarea', 'rows' => 4, 'maxlen' => 2000, 'required' => true], post('body')) ?>
  <p class="muted small">The statement itself doesn't change. If a credit is agreed, it is taken off your next statement. You don't have to pay this line while it is being checked.</p>
  <button class="btn pri" type="submit">Send</button>
</form>
<?php else: ?>
<section class="card"><h2><?= h(DISPUTE_REASONS[$d['reason']] ?? 'Dispute') ?></h2>
  <?= dispute_thread_html($d, false) ?>
  <?php if ($d['status'] === 'open'): ?>
  <form method="post" action="<?= h($self) ?>" class="form"><?= csrf_field() ?><input type="hidden" name="do" value="message">
    <?= field('body', ['label' => 'Add a message', 'type' => 'textarea', 'rows' => 3, 'maxlen' => 2000, 'required' => true], $err ? post('body') : '') ?>
    <button class="btn pri" type="submit">Send</button></form>
  <form method="post" action="<?= h($self) ?>" data-confirm="Close this dispute? You can't open it again."><?= csrf_field() ?><input type="hidden" name="do" value="withdraw"><p><button class="btn ghost" type="submit">I no longer question this</button></p></form>
  <?php endif; ?>
</section>
<?php endif;
layout_end();
