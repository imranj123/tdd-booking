<?php
declare(strict_types=1);

// Guest records: everyone who booked this property, their stays and private notes. Staff with bookings.manage.
$pid = tenant_id();
$p = current_property();
if (!isset($params['id'])) {
    $s = mb_substr(query('q'), 0, 100);
    $where = 'g.property_id = ?';
    $args = [$pid];
    if ($s !== '') {
        $like = '%' . addcslashes($s, '%_\\') . '%';
        $where .= ' AND (g.name LIKE ? OR g.email LIKE ? OR g.phone LIKE ?)';
        array_push($args, $like, $like, $like);
    }
    $list = rows("SELECT g.*, COUNT(b.id) AS stays, COALESCE(SUM(b.total), 0) AS spent, MAX(b.check_in) AS last_stay
        FROM guests g LEFT JOIN bookings b ON b.property_id = g.property_id AND b.guest_id = g.id AND " . GUEST_STAY_SQL . "
        WHERE $where GROUP BY g.id ORDER BY last_stay IS NULL, last_stay DESC, g.id DESC LIMIT 200", $args);
    layout_start('Guests', ['zone' => 'dashboard']);
    page_head('Guests', 'Everyone who booked with you, by email address. Notes are only seen by your team.');
    ?>
<form method="get" action="/dashboard/guests" class="card filters"><input name="q" value="<?= h($s) ?>" placeholder="Name, email or phone" aria-label="Search guests"><button class="btn" type="submit">Search</button></form>
<?php if (!$list): ?><div class="card empty"><p><?= $s === '' ? 'Guests appear here after their first booking.' : 'No guest matches.' ?></p></div><?php else: ?>
<div class="table-wrap card"><table class="table"><thead><tr><th>Guest</th><th>Country</th><th class="num">Stays</th><th class="num">Spent</th><th>Last stay</th></tr></thead><tbody>
<?php foreach ($list as $g): ?><tr><td><a href="/dashboard/guests/<?= (int)$g['id'] ?>"><b><?= h($g['name']) ?></b></a><br><span class="muted small"><?= h($g['email']) ?></span></td>
  <td><?= h($g['country'] ?? '') ?></td><td class="num"><?= (int)$g['stays'] ?></td><td class="num nowrap"><?= h(money($g['spent'], $p['currency'])) ?></td><td class="nowrap"><?= $g['last_stay'] ? h(nice_date($g['last_stay'])) : '—' ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endif;
    layout_end();
    return;
}
$g = scoped_find('guests', (int)$params['id']);
if (!$g) abort(404);
$self = '/dashboard/guests/' . (int)$g['id'];
if (is_post()) {
    $body = trim(post('body'));
    if ($body === '' || mb_strlen($body) > 2000) flash('Write a note of up to 2000 characters.', 'err');
    else {
        scoped_insert('guest_notes', ['guest_id' => $g['id'], 'user_id' => current_user()['id'], 'body' => $body, 'created_at' => now()]);
        log_activity('guest.note_added', ['property_id' => $pid, 'entity_type' => 'guest', 'entity_id' => (int)$g['id']]);
        flash('Note saved.');
    }
    redirect($self);
}
$stays = rows('SELECT * FROM bookings WHERE property_id = ? AND guest_id = ? ORDER BY check_in DESC LIMIT 100', [$pid, $g['id']]);
$notes = rows('SELECT n.*, u.name AS user_name FROM guest_notes n LEFT JOIN users u ON u.id = n.user_id WHERE n.property_id = ? AND n.guest_id = ? ORDER BY n.id DESC', [$pid, $g['id']]);
$real = array_filter($stays, fn($b) => in_array($b['status'], ['confirmed', 'checked_in', 'checked_out', 'no_show'], true) && !$b['is_test']);
layout_start($g['name'], ['zone' => 'dashboard', 'active' => '/dashboard/guests']);
page_head($g['name'], count($real) . ' stay' . (count($real) === 1 ? '' : 's') . ' · ' . money(from_cents(array_sum(array_map(fn($b) => to_cents($b['total']), $real))), $p['currency']), '<a class="btn ghost" href="/dashboard/guests">All guests</a>');
?>
<div class="grid-main"><div class="stack">
<section class="card"><h2>Bookings</h2><ul class="feed">
<?php foreach ($stays as $b): ?><li><a href="/dashboard/bookings/<?= (int)$b['id'] ?>"><b><?= h($b['reference']) ?></b></a> <?= booking_status_badge($b) ?><br>
  <span class="muted small"><?= h(nice_date($b['check_in'])) ?> → <?= h(nice_date($b['check_out'])) ?> · <?= h(money($b['total'], $b['currency'])) ?></span></li><?php endforeach; ?>
</ul></section>
<section class="card"><h2>Notes</h2>
  <form method="post" action="<?= h($self) ?>" class="form"><?= csrf_field() ?><?= field('body', ['label' => 'Add a note (only your team sees it)', 'type' => 'textarea', 'rows' => 3, 'required' => true, 'placeholder' => 'Likes a quiet room, allergic to nuts, celebrates anniversaries in June…'], '') ?><button class="btn pri" type="submit">Save note</button></form>
  <?php if ($notes): ?><ul class="feed"><?php foreach ($notes as $n): ?><li><?= nl2br(h($n['body'])) ?><br><span class="muted small"><?= h($n['user_name'] ?? 'Someone') ?> · <?= h(nice_datetime($n['created_at'])) ?></span></li><?php endforeach; ?></ul><?php endif; ?>
</section></div>
<aside class="card"><h2>Contact</h2><dl class="facts">
  <div><dt>Email</dt><dd><a href="mailto:<?= h($g['email']) ?>"><?= h($g['email']) ?></a></dd></div>
  <div><dt>Phone</dt><dd><?= h($g['phone'] ?: '—') ?></dd></div>
  <div><dt>Country</dt><dd><?= h($g['country'] ?: '—') ?></dd></div>
  <div><dt>Thank-you emails</dt><dd><?= $g['unsubscribed_at'] ? 'Turned off by the guest' : 'On' ?></dd></div>
</dl><p class="muted small">Details follow the guest's latest booking. Someone using another email address has a separate record.</p></aside></div>
<?php layout_end();
