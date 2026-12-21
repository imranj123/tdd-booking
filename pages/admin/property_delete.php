<?php
declare(strict_types=1);

// Super admin deletes a property that never did real business. The address must be typed to confirm.
$p = row('SELECT * FROM properties WHERE id = ?', [(int)$params['id']]);
if (!$p) abort(404);
if (post('confirm') !== $p['slug']) {
    flash('Type the property\'s address exactly to delete it.', 'err');
    redirect('/admin/properties/' . (int)$p['id']);
}
$err = delete_property($p, (int)current_user()['id']);
if ($err) {
    flash($err, 'err');
    redirect('/admin/properties/' . (int)$p['id']);
}
flash($p['name'] . ' was deleted.');
redirect('/admin/properties');
