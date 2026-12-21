<?php
declare(strict_types=1);

// Support tickets with the platform team (owner and manager). Internal team notes are never shown here.
$pid = tenant_id();
$me = (int)current_user()['id'];
if (!isset($params['id'])) {
    $errors = [];
    $v = ['subject' => '', 'body' => ''];
    if (is_post()) {
        $v = ['subject' => post('subject'), 'body' => post('body')];
        [$id, $errors] = open_ticket($pid, $me, $v['subject'], $v['body']);
        if ($id) { flash('Sent. We will answer by email and here.'); redirect('/dashboard/support/' . $id); }
    }
    $list = scoped_rows('support_tickets', '1 = 1', [], 'last_message_at DESC');
    layout_start('Support', ['zone' => 'dashboard']);
    page_head('Support', 'Ask the ' . BRAND . ' team for help. Please don\'t send passwords, card numbers or gateway keys.');
    ?>
<div class="grid-main"><div class="card">
<?php if (!$list): ?><p class="muted">No tickets yet.</p><?php else: ?><ul class="feed">
<?php foreach ($list as $t): ?><li><a href="/dashboard/support/<?= (int)$t['id'] ?>"><b><?= h($t['subject']) ?></b></a> <?= badge(TICKET_STATUSES[$t['status']], $t['status'] === 'answered' ? 'ok' : '') ?><br><span class="muted small"><?= h(nice_datetime($t['last_message_at'])) ?></span></li><?php endforeach; ?></ul><?php endif; ?>
</div>
<form method="post" action="/dashboard/support" class="card form"><?= csrf_field() ?><h2>New ticket</h2>
  <?= field('subject', ['label' => 'Subject', 'required' => true, 'maxlen' => 150], $v['subject'], $errors['subject'] ?? null) ?>
  <?= field('body', ['label' => 'Message', 'type' => 'textarea', 'rows' => 6, 'required' => true, 'maxlen' => 5000], $v['body'], $errors['body'] ?? null) ?>
  <button class="btn pri" type="submit">Send</button></form></div>
<?php
    layout_end();
    return;
}
$t = scoped_find('support_tickets', (int)$params['id']);
if (!$t) abort(404);
$self = '/dashboard/support/' . (int)$t['id'];
if (is_post()) {
    if (post('do') === 'close') set_ticket_status($t, 'closed');
    elseif ($err = ticket_reply($t, $me, post('body'), false)) flash($err, 'err');
    redirect($self);
}
layout_start($t['subject'], ['zone' => 'dashboard', 'active' => '/dashboard/support']);
page_head($t['subject'], TICKET_STATUSES[$t['status']], '<a class="btn ghost" href="/dashboard/support">All tickets</a>');
?>
<section class="card"><ul class="feed"><?php foreach (ticket_messages($t, false) as $m): ?><li<?= $m['from_staff'] ? ' class="staff"' : '' ?>><b><?= h($m['from_staff'] ? BRAND . ' team' : ($m['user_name'] ?? 'You')) ?></b> <span class="muted small"><?= h(nice_datetime($m['created_at'])) ?></span><br><?= nl2br(h($m['body'])) ?></li><?php endforeach; ?></ul></section>
<form method="post" action="<?= h($self) ?>" class="card form"><?= csrf_field() ?>
  <?= field('body', ['label' => $t['status'] === 'closed' ? 'Reply (opens the ticket again)' : 'Reply', 'type' => 'textarea', 'rows' => 4, 'required' => true, 'maxlen' => 5000], '') ?>
  <div class="form-actions"><button class="btn pri" type="submit">Send</button><?php if ($t['status'] !== 'closed'): ?><button class="btn ghost" type="submit" name="do" value="close" formnovalidate>Close ticket</button><?php endif; ?></div></form>
<?php layout_end();
