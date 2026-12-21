<?php
declare(strict_types=1);

// Super admin: every property's support tickets. Internal notes stay here.
$me = (int)current_user()['id'];
if (!isset($params['id'])) {
    $status = isset(TICKET_STATUSES[query('status')]) ? query('status') : 'open';
    $list = rows('SELECT t.*, p.name AS property_name FROM support_tickets t JOIN properties p ON p.id = t.property_id WHERE t.status = ? ORDER BY t.last_message_at DESC LIMIT 300', [$status]);
    layout_start('Support', ['zone' => 'admin']);
    page_head('Support', 'Tickets from properties.');
    echo '<nav class="tabs" aria-label="Filter">';
    foreach (TICKET_STATUSES as $k => $l) echo '<a href="/admin/support?status=' . $k . '"' . ($status === $k ? ' class="on" aria-current="page"' : '') . '>' . h($l) . '</a>';
    echo '</nav>';
    if (!$list): ?><div class="card empty"><p>No tickets here.</p></div><?php else: ?>
<div class="table-wrap card"><table class="table"><thead><tr><th>Subject</th><th>Property</th><th>Last message</th></tr></thead><tbody>
<?php foreach ($list as $t): ?><tr><td><a href="/admin/support/<?= (int)$t['id'] ?>"><b><?= h($t['subject']) ?></b></a></td><td><?= h($t['property_name']) ?></td><td class="nowrap small"><?= h(nice_datetime($t['last_message_at'])) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endif;
    layout_end();
    return;
}
$t = row('SELECT t.*, p.name AS property_name FROM support_tickets t JOIN properties p ON p.id = t.property_id WHERE t.id = ?', [(int)$params['id']]);
if (!$t) abort(404);
$self = '/admin/support/' . (int)$t['id'];
if (is_post()) {
    if (in_array(post('do'), ['close', 'reopen'], true)) set_ticket_status($t, post('do') === 'close' ? 'closed' : 'open');
    elseif ($err = ticket_reply($t, $me, post('body'), true, post('do') === 'note')) flash($err, 'err');
    else flash(post('do') === 'note' ? 'Note saved (only super admins see it).' : 'Reply sent.');
    redirect($self);
}
$opener = row('SELECT name, email FROM users WHERE id = ?', [$t['opened_by']]);
layout_start($t['subject'], ['zone' => 'admin', 'active' => '/admin/support']);
page_head($t['subject'], $t['property_name'] . ' · ' . TICKET_STATUSES[$t['status']] . ($opener ? ' · ' . $opener['name'] . ' (' . $opener['email'] . ')' : ''), '<a class="btn ghost" href="/admin/support">All tickets</a> <a class="btn ghost" href="/admin/properties/' . (int)$t['property_id'] . '">Property</a>');
?>
<section class="card"><ul class="feed"><?php foreach (ticket_messages($t, true) as $m): ?><li><b><?= h($m['user_name'] ?? '?') ?></b> <?= $m['internal'] ? badge('Internal note', 'warn') : ($m['from_staff'] ? badge(BRAND . ' team', 'ok') : '') ?> <span class="muted small"><?= h(nice_datetime($m['created_at'])) ?></span><br><?= nl2br(h($m['body'])) ?></li><?php endforeach; ?></ul></section>
<form method="post" action="<?= h($self) ?>" class="card form"><?= csrf_field() ?>
  <?= field('body', ['label' => 'Message', 'type' => 'textarea', 'rows' => 4, 'required' => true, 'maxlen' => 5000], '') ?>
  <div class="form-actions"><button class="btn pri" type="submit" name="do" value="reply">Send reply</button><button class="btn" type="submit" name="do" value="note">Save internal note</button>
  <button class="btn ghost" type="submit" name="do" value="<?= $t['status'] === 'closed' ? 'reopen' : 'close' ?>" formnovalidate><?= $t['status'] === 'closed' ? 'Open again' : 'Close' ?></button></div></form>
<?php layout_end();
