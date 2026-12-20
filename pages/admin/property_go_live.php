<?php
declare(strict_types=1);

// Super admin switches a draft property on.
$p = row('SELECT * FROM properties WHERE id = ?', [(int)$params['id']]);
if (!$p) abort(404);
go_live($p) ? flash($p['name'] . ' is live. Its test bookings were cancelled.') : flash('This property is not a draft.', 'err');
redirect('/admin/properties/' . (int)$p['id']);
