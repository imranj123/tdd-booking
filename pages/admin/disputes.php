<?php
declare(strict_types=1);

// Super admin: disputes about statement lines. Agreeing a credit never edits the statement; the credit goes on the next one.
$base = 'SELECT d.*, p.name AS property_name, s.number, l.reference, l.description FROM commission_disputes d JOIN properties p ON p.id = d.property_id
    JOIN statements s ON s.id = d.statement_id AND s.property_id = d.property_id JOIN statement_lines l ON l.id = d.statement_line_id AND l.property_id = d.property_id';
if (!isset($params['id'])) {
    $list = rows("$base ORDER BY (d.status = 'open') DESC, d.updated_at DESC, d.id DESC LIMIT 200");
    layout_start('Disputes', ['zone' => 'admin']);
    page_head('Disputes', 'Charges that properties are questioning.');
    if (!$list): ?><div class="card empty"><p>No disputes.</p></div><?php else: ?>
<div class="table-wrap card"><table class="table"><thead><tr><th>Property</th><th>Statement</th><th>Line</th><th>Reason</th><th>Status</th><th class="num">Amount</th></tr></thead><tbody>
<?php foreach ($list as $d): ?><tr><td><a href="/admin/disputes/<?= (int)$d['id'] ?>"><b><?= h($d['property_name']) ?></b></a></td><td><?= h($d['number']) ?></td><td><?= h($d['reference'] ?: $d['description']) ?></td>
  <td class="small"><?= h(DISPUTE_REASONS[$d['reason']] ?? '') ?></td><td><?= dispute_badge($d) ?></td><td class="num nowrap"><?= h(money($d['line_amount'], $d['currency'])) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endif;
    layout_end();
    return;
}
$d = row("$base WHERE d.id = ?", [(int)$params['id']]);
if (!$d) abort(404);
$self = '/admin/disputes/' . (int)$d['id'];
$err = null;
if (is_post()) {
    $uid = (int)current_user()['id'];
    $do = post('do');
    $err = $do === 'message' ? add_dispute_message($d, post('body'), $uid, true) : decide_dispute($d, $do, post('credit'), post('body'), $uid);
    if (!$err) { flash('Sent to the owner.'); redirect($self); }
}
$max = from_cents(dispute_max_credit($d));
layout_start('Dispute', ['zone' => 'admin', 'active' => '/admin/disputes']);
page_head($d['property_name'], 'Statement ' . $d['number'], '<a class="btn ghost" href="/admin/disputes">All disputes</a> <a class="btn" href="/admin/billing/' . (int)$d['statement_id'] . '">Open statement</a>');
if ($err) echo '<div class="flash err" role="alert">' . h($err) . '</div>';
?>
<section class="card"><div class="card-head"><h2><?= h($d['reference'] ?: 'Adjustment') ?> · <?= h(money($d['line_amount'], $d['currency'])) ?></h2><?= dispute_badge($d) ?></div>
  <p class="muted"><?= h($d['description']) ?></p><p><b><?= h(DISPUTE_REASONS[$d['reason']] ?? '') ?></b></p>
  <?= dispute_thread_html($d, true) ?></section>
<?php if ($d['status'] === 'open'): ?>
<form method="post" action="<?= h($self) ?>" class="card form"><?= csrf_field() ?>
  <?= field('body', ['label' => 'Your reply (the owner sees this)', 'type' => 'textarea', 'rows' => 4, 'maxlen' => 2000, 'required' => true], $err ? post('body') : '') ?>
  <?= field('credit', ['label' => 'Credit, if you agree (up to ' . money($max, $d['currency']) . ')'], $err ? post('credit') : $max) ?>
  <p class="muted small">The credit goes on the property's next statement. Choosing "Agree the credit" or "Keep the charge" closes the dispute.</p>
  <div class="form-actions"><button class="btn pri" type="submit" name="do" value="accepted">Agree the credit</button>
    <button class="btn" type="submit" name="do" value="rejected">Keep the charge</button>
    <button class="btn ghost" type="submit" name="do" value="message">Only reply</button></div>
</form>
<?php endif;
layout_end();
