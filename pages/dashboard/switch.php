<?php
declare(strict_types=1);

$u = current_user();
$id = (int)post('property_id');
if (!user_can_open_property($u, $id)) {
    log_activity('dashboard.switch_denied', ['meta' => ['property_id' => $id]]);
    abort(403, 'You\'re not on the team for that property.');
}
$_SESSION['property_id'] = $id;
log_activity('dashboard.switched', ['property_id' => $id]);
redirect('/dashboard');
