<?php
declare(strict_types=1);

// Payments that need a person, plus recent refunds and chargebacks. Owner + manager.
$pid = tenant_id();
$self = '/dashboard/payment-checks';
if (is_post()) {
    if (post('do') === 'check') {
        $n = reconcile_property($pid);
        flash($n ? "$n to look at." : 'Everything matches.');
    } elseif (post('do') === 'resolve') {
        $err = resolve_recon_item($pid, (int)post('id'), post('note'), (int)current_user()['id']);
        $err ? flash($err, 'err') : flash('Marked as dealt with.');
    }
    redirect($self);
}
$open = rows("SELECT r.*, b.reference FROM reconciliation_items r JOIN bookings b ON b.id = r.booking_id AND b.property_id = r.property_id WHERE r.property_id = ? AND r.status = 'open' ORDER BY r.id DESC LIMIT 200", [$pid]);
$closed = rows("SELECT r.*, b.reference, u.name AS user_name FROM reconciliation_items r JOIN bookings b ON b.id = r.booking_id AND b.property_id = r.property_id LEFT JOIN users u ON u.id = r.resolved_by
    WHERE r.property_id = ? AND r.status = 'resolved' ORDER BY r.resolved_at DESC, r.id DESC LIMIT 20", [$pid]);
$back = rows("SELECT pay.*, b.reference FROM payments pay JOIN bookings b ON b.id = pay.booking_id AND b.property_id = pay.property_id
    WHERE pay.property_id = ? AND pay.status IN ('refunded', 'chargedback') AND pay.updated_at >= ? ORDER BY pay.updated_at DESC, pay.id DESC LIMIT 100", [$pid, date('Y-m-d H:i:s', time() - 90 * 86400)]);

layout_start('Payment checks', ['zone' => 'dashboard']);
page_head('Payment checks', 'Checked every night. Guests pay into your own account, so refunds are made there by you and only recorded here.',
    '<form method="post" action="' . h($self) . '" class="inline">' . csrf_field() . '<input type="hidden" name="do" value="check"><button class="btn pri" type="submit">Check now</button></form>');
echo $open ? recon_list_html($open, $self, fn($x) => '/dashboard/bookings/' . (int)$x['booking_id']) : '<div class="card empty"><p>No payments need your attention.</p></div>';
?>
<section class="card"><h2>Refunds and chargebacks, last 90 days</h2>
<?php if (!$back): ?><p class="muted">None.</p><?php else: ?>
  <div class="table-wrap"><table class="table"><thead><tr><th>Date</th><th>Booking</th><th>Type</th><th>Note</th><th class="num">Amount</th></tr></thead><tbody>
  <?php foreach ($back as $x): ?><tr><td class="small nowrap"><?= h(nice_date($x['updated_at'])) ?></td><td><a href="/dashboard/bookings/<?= (int)$x['booking_id'] ?>"><?= h($x['reference']) ?></a></td>
    <td><?= $x['status'] === 'refunded' ? badge('Refund') : badge('Chargeback', 'err') ?></td><td class="small"><?= h($x['note']) ?></td><td class="num nowrap"><?= h(money($x['amount'], $x['currency'])) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?></section>
<?php if ($closed): ?><section class="card"><h2>Recently closed</h2><ul class="feed">
  <?php foreach ($closed as $x): ?><li><b><?= h($x['reference']) ?></b> · <?= h(RECON_KINDS[$x['kind']][0] ?? $x['kind']) ?> · <?= h(money($x['amount'], $x['currency'])) ?><br>
    <span class="muted small"><?= h($x['note']) ?> · <?= h($x['user_name'] ?? 'closed by itself') ?>, <?= h(nice_date($x['resolved_at'])) ?></span></li><?php endforeach; ?>
</ul></section><?php endif;
layout_end();
