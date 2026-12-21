<?php
declare(strict_types=1);

// Questions from the booking page, and quotes sent back. Staff with bookings.manage.
$pid = tenant_id();
$p = current_property();
if (!isset($params['id'])) {
    $status = isset(ENQUIRY_STATUSES[query('status')]) ? query('status') : '';
    $list = rows('SELECT * FROM enquiries WHERE property_id = ?' . ($status ? ' AND status = ?' : " AND status IN ('new', 'quoted')") . ' ORDER BY id DESC LIMIT 200', $status ? [$pid, $status] : [$pid]);
    layout_start('Enquiries', ['zone' => 'dashboard']);
    page_head('Enquiries', 'Questions guests sent from your booking page. Answer with a quote they can book in one click.');
    echo '<nav class="tabs" aria-label="Filter"><a href="/dashboard/enquiries"' . ($status === '' ? ' class="on" aria-current="page"' : '') . '>Open</a>';
    foreach (ENQUIRY_STATUSES as $k => $l) echo '<a href="/dashboard/enquiries?status=' . $k . '"' . ($status === $k ? ' class="on" aria-current="page"' : '') . '>' . h($l) . '</a>';
    echo '</nav>';
    if (!$list): ?><div class="card empty"><p>No enquiries here.</p></div><?php else: ?>
<div class="table-wrap card"><table class="table"><thead><tr><th>Guest</th><th>Stay</th><th>Question</th><th>Status</th><th>Received</th></tr></thead><tbody>
<?php foreach ($list as $e): ?><tr><td><a href="/dashboard/enquiries/<?= (int)$e['id'] ?>"><b><?= h($e['name']) ?></b></a></td>
  <td class="nowrap small"><?= $e['check_in'] ? h(nice_date($e['check_in']) . ' → ' . nice_date($e['check_out'])) : '—' ?></td>
  <td class="small"><?= h(mb_strimwidth($e['message'], 0, 90, '…')) ?></td><td><?= badge(ENQUIRY_STATUSES[$e['status']], $e['status'] === 'new' ? 'warn' : ($e['status'] === 'booked' ? 'ok' : '')) ?></td><td class="nowrap small"><?= h(nice_datetime($e['created_at'])) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endif;
    layout_end();
    return;
}
$e = scoped_find('enquiries', (int)$params['id']);
if (!$e) abort(404);
$self = '/dashboard/enquiries/' . (int)$e['id'];
$types = scoped_rows('room_types', 'is_active = 1', [], 'sort_order, id');
$errors = [];
$v = ['check_in' => $e['check_in'], 'check_out' => $e['check_out'], 'adults' => $e['adults'], 'children' => $e['children'], 'valid_days' => 3, 'total' => '', 'note' => '', 'qty' => []];
$hint = null;
if (is_post()) {
    $do = post('do');
    if ($do === 'close' || $do === 'reopen') {
        scoped_update('enquiries', (int)$e['id'], ['status' => $do === 'close' ? 'closed' : 'new', 'updated_at' => now()]);
        redirect($self);
    }
    if ($do === 'withdraw') {
        $qt = scoped_rows('quotes', 'id = ? AND enquiry_id = ? AND status = ?', [(int)post('quote'), $e['id'], 'sent'])[0] ?? null;
        if ($qt) { scoped_update('quotes', (int)$qt['id'], ['status' => 'withdrawn', 'updated_at' => now()]); flash('Quote withdrawn. Its link no longer works.'); }
        redirect($self);
    }
    $v = array_intersect_key($_POST, $v) + $v;
    if ($do === 'price') {
        [$search, $serr] = validate_search($p, $v);
        if (!$serr) {
            [$sel, $rooms, $err] = check_selection($p, $search, $v['qty']);
            if (!$err) {
                $pb = price_booking($p, $search['check_in'], $search['check_out'], $rooms, ['guests' => array_sum(array_map(fn($r) => $r['adults'] + $r['children'], $rooms)), 'enforce_lead' => false]);
                $hint = 'Your usual price for this: ' . money($pb['total'], $p['currency']) . '. Rooms are free right now.';
                if ($v['total'] === '') $v['total'] = $pb['total'];
            } else $hint = $err;
        } else $hint = implode(' ', $serr);
    } elseif ($do === 'quote') {
        [$row, $errors] = quote_from_form($p, $e, $v);
        if ($row) {
            $qt = send_quote($p, $e, $row);
            flash('Quote sent to ' . $e['email'] . '.');
            redirect($self);
        }
    }
}
$quotes = scoped_rows('quotes', 'enquiry_id = ?', [$e['id']], 'id DESC');
layout_start('Enquiry', ['zone' => 'dashboard', 'active' => '/dashboard/enquiries']);
page_head($e['name'], ENQUIRY_STATUSES[$e['status']] . ' · received ' . nice_datetime($e['created_at']), '<a class="btn ghost" href="/dashboard/enquiries">All enquiries</a>');
?>
<div class="grid-main"><div class="stack">
<section class="card"><h2>Question</h2><p><?= nl2br(h($e['message'])) ?></p>
  <dl class="facts"><div><dt>Stay</dt><dd><?= $e['check_in'] ? h(nice_date($e['check_in']) . ' → ' . nice_date($e['check_out'])) : 'No dates given' ?></dd></div>
  <div><dt>Guests</dt><dd><?= (int)$e['adults'] ?> adults<?= $e['children'] ? ', ' . (int)$e['children'] . ' children' : '' ?></dd></div></dl></section>
<?php if ($quotes): ?><section class="card"><h2>Quotes</h2><ul class="feed">
<?php foreach ($quotes as $qt): $open = quote_is_open($qt); ?><li><b><?= h(money($qt['total'], $qt['currency'])) ?></b> · <?= h(quote_rooms_text($pid, $qt)) ?> · <?= h(nice_date($qt['check_in'])) ?> → <?= h(nice_date($qt['check_out'])) ?>
  <?= badge($qt['status'] === 'sent' && !$open ? 'Ended' : QUOTE_STATUSES[$qt['status']], $qt['status'] === 'accepted' ? 'ok' : '') ?>
  <?php if ($qt['booking_id']): ?> <a href="/dashboard/bookings/<?= (int)$qt['booking_id'] ?>">Open booking</a><?php endif; ?><br>
  <span class="muted small">Ends <?= h(nice_datetime($qt['expires_at'])) ?></span>
  <?php if ($open): ?><form method="post" action="<?= h($self) ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="withdraw"><input type="hidden" name="quote" value="<?= (int)$qt['id'] ?>"><button class="btn sm ghost" type="submit">Withdraw</button></form><?php endif; ?></li>
<?php endforeach; ?></ul></section><?php endif; ?>
<?php if ($e['status'] !== 'closed'): ?>
<form method="post" action="<?= h($self) ?>" class="card form"><?= csrf_field() ?>
  <h2>Send a quote</h2>
  <p class="muted small">The guest gets a link to book at this price. Rooms are not held until they book, and availability is checked again then.</p>
  <?php if ($errors): ?><div class="flash err" role="alert"><?= h(implode(' ', $errors)) ?></div><?php endif; ?>
  <?php if ($hint): ?><div class="flash info"><?= h($hint) ?></div><?php endif; ?>
  <div class="grid-2"><?= field('check_in', ['label' => 'Check-in', 'type' => 'date', 'required' => true], $v['check_in']) ?><?= field('check_out', ['label' => 'Check-out', 'type' => 'date', 'required' => true], $v['check_out']) ?>
    <?= field('adults', ['label' => 'Adults', 'type' => 'int', 'required' => true], $v['adults']) ?><?= field('children', ['label' => 'Children', 'type' => 'int'], $v['children']) ?></div>
  <fieldset><legend>Rooms</legend><div class="grid-2"><?php foreach ($types as $t): ?><?= field('qty[' . (int)$t['id'] . ']', ['label' => $t['name'], 'type' => 'int', 'id' => 'qty_' . (int)$t['id']], $v['qty'][$t['id']] ?? '') ?><?php endforeach; ?></div></fieldset>
  <div class="grid-2"><?= field('total', ['label' => 'Total price (' . $p['currency'] . ')', 'type' => 'decimal', 'required' => true], $v['total']) ?><?= field('valid_days', ['label' => 'Valid for (days)', 'type' => 'int', 'required' => true], $v['valid_days']) ?></div>
  <?= field('note', ['label' => 'Message to the guest', 'type' => 'textarea', 'rows' => 3, 'maxlen' => 2000], $v['note']) ?>
  <div class="form-actions"><button class="btn" type="submit" name="do" value="price">Work out our usual price</button><button class="btn pri" type="submit" name="do" value="quote">Send quote</button></div>
</form>
<?php endif; ?>
</div>
<aside class="card"><h2>Contact</h2><dl class="facts"><div><dt>Email</dt><dd><a href="mailto:<?= h($e['email']) ?>"><?= h($e['email']) ?></a></dd></div><div><dt>Phone</dt><dd><?= h($e['phone'] ?: '—') ?></dd></div><div><dt>Language</dt><dd><?= h(LANGUAGES[$e['lang']] ?? $e['lang']) ?></dd></div></dl>
  <form method="post" action="<?= h($self) ?>"><?= csrf_field() ?><input type="hidden" name="do" value="<?= $e['status'] === 'closed' ? 'reopen' : 'close' ?>"><button class="btn ghost" type="submit"><?= $e['status'] === 'closed' ? 'Open again' : 'Close without a quote' ?></button></form></aside></div>
<?php layout_end();
