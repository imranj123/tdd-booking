<?php
declare(strict_types=1);

// Super admin jumps into a property's dashboard (acts with owner rights there).
$id = (int)$params['id'];
if (!val('SELECT id FROM properties WHERE id = ?', [$id])) abort(404);
$_SESSION['property_id'] = $id;
log_activity('admin.opened_dashboard', ['property_id' => $id]);
redirect('/dashboard');
