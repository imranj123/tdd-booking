<?php
declare(strict_types=1);

// Super admin: open payment checks of every property.
if (is_post()) {
    if (post('do') === 'check') {
        $n = reconcile_all();
        flash($n ? "$n to look at." : 'Everything matches.');
    } elseif (post('do') === 'resolve') {
        $pid = (int)val('SELECT property_id FROM reconciliation_items WHERE id = ?', [(int)post('id')]);
        $err = resolve_recon_item($pid, (int)post('id'), post('note'), (int)current_user()['id']);
        $err ? flash($err, 'err') : flash('Marked as dealt with.');
    }
    redirect('/admin/payment-checks');
}
$open = rows("SELECT r.*, b.reference, p.name AS property_name FROM reconciliation_items r JOIN bookings b ON b.id = r.booking_id AND b.property_id = r.property_id JOIN properties p ON p.id = r.property_id
    WHERE r.status = 'open' ORDER BY r.id DESC LIMIT 300");
layout_start('Payment checks', ['zone' => 'admin']);
page_head('Payment checks', 'Checked every night. Each property refunds guests from its own account.',
    '<form method="post" action="/admin/payment-checks" class="inline">' . csrf_field() . '<input type="hidden" name="do" value="check"><button class="btn pri" type="submit">Check now</button></form>');
echo $open ? recon_list_html($open, '/admin/payment-checks', fn($x) => '') : '<div class="card empty"><p>No payments need attention.</p></div>';
layout_end();
