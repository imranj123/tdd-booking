<?php
declare(strict_types=1);

$id = isset($params['id']) ? (int)$params['id'] : null;
$plan = $id ? row('SELECT * FROM plans WHERE id = ?', [$id]) : null;
if ($id && !$plan) abort(404);

$defs = [
    'name' => ['label' => 'Plan name', 'required' => true, 'maxlen' => 100],
    'billing_type' => ['label' => 'Billing type', 'type' => 'select', 'options' => BILLING_TYPES, 'required' => true],
    'monthly_fee_lkr' => ['label' => 'Monthly fee (LKR)', 'type' => 'decimal', 'min' => 0, 'max' => 9999999999, 'help' => 'For monthly and hybrid plans.'],
    'commission_percent' => ['label' => 'Commission %', 'type' => 'decimal', 'min' => 0, 'max' => 100, 'help' => 'For commission and hybrid plans. No-shows and refunds only count what the property kept.'],
    'commission_base' => ['label' => 'Commission is charged on', 'type' => 'select', 'options' => ['excl_tax' => 'Booking total without service charge and VAT', 'incl_tax' => 'Booking total including taxes'], 'required' => true],
    'commission_sources' => ['label' => 'Bookings that pay commission', 'type' => 'select', 'options' => ['website' => 'Website bookings only', 'website,manual' => 'Website bookings and bookings staff enter by hand'], 'required' => true, 'help' => 'Airbnb, Booking.com and other OTA bookings never pay commission.'],
    'max_units' => ['label' => 'Max units', 'type' => 'int', 'min' => 1, 'max' => 100000, 'help' => 'Leave blank for unlimited.'],
    'is_active' => ['label' => 'Active (can be given to properties)', 'type' => 'checkbox'],
];
$names = array_keys($defs);
$values = $plan ?? ['billing_type' => 'monthly', 'is_active' => '1', 'commission_base' => 'excl_tax', 'commission_sources' => 'website'];
$errors = [];

if (is_post()) {
    [$data, $errors] = validate_fields($defs, $names, $_POST);
    $bt = $data['billing_type'] ?? '';
    if (in_array($bt, ['monthly', 'hybrid'], true) && $data['monthly_fee_lkr'] === null) $errors['monthly_fee_lkr'] = 'Enter the monthly fee.';
    if (in_array($bt, ['commission', 'hybrid'], true) && $data['commission_percent'] === null) $errors['commission_percent'] = 'Enter the commission.';
    if ($bt === 'monthly') $data['commission_percent'] = null;
    if ($bt === 'commission') $data['monthly_fee_lkr'] = null;
    if (!$errors) {
        if ($plan) {
            update_where('plans', $data, 'id = ?', [$id]);
            log_activity('plan.updated', ['entity_type' => 'plan', 'entity_id' => $id, 'meta' => ['name' => $data['name'], 'changes' => change_set($plan, $data)]]);
        } else {
            $id = insert('plans', $data + ['created_at' => now(), 'updated_at' => now()]);
            log_activity('plan.created', ['entity_type' => 'plan', 'entity_id' => $id, 'meta' => ['name' => $data['name']]]);
        }
        flash('Plan saved.');
        redirect('/admin/plans');
    }
    $values = array_merge($values, array_intersect_key($_POST, $defs));
}

$title = $plan ? 'Edit plan' : 'New plan';
layout_start($title, ['zone' => 'admin', 'active' => '/admin/plans']);
page_head($title);
?>
<form method="post" class="card form narrow-left">
  <?= csrf_field() ?>
  <?= fields($defs, $names, $values, $errors) ?>
  <div class="form-actions"><button class="btn pri" type="submit">Save plan</button><a class="btn ghost" href="/admin/plans">Cancel</a></div>
</form>
<?php layout_end();
