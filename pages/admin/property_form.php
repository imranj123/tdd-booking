<?php
declare(strict_types=1);

$id = isset($params['id']) ? (int)$params['id'] : null;
$property = $id ? row('SELECT * FROM properties WHERE id = ?', [$id]) : null;
if ($id && !$property) abort(404);

$names = array_merge(...array_values(PROPERTY_GROUPS));
$values = $property ?? property_defaults();
$errors = [];

if (is_post()) {
    [$data, $errors] = validate_property($names, $_POST, $id);
    if (!$errors) {
        if ($property) {
            update_where('properties', $data, 'id = ?', [$id]);
            $changed = array_keys(array_filter($data, fn($v, $k) => (string)$v !== (string)$property[$k], ARRAY_FILTER_USE_BOTH));
            log_activity('property.updated', ['property_id' => $id, 'entity_type' => 'property', 'entity_id' => $id, 'meta' => ['fields' => $changed]]);
            flash('Property saved.');
        } else {
            $id = insert('properties', $data + ['created_at' => now(), 'updated_at' => now()]);
            insert('property_payment_settings', ['property_id' => $id, 'updated_at' => now()]);
            log_activity('property.created', ['property_id' => $id, 'entity_type' => 'property', 'entity_id' => $id, 'meta' => ['name' => $data['name']]]);
            flash('Property created. Next, add its owner.');
        }
        redirect('/admin/properties/' . $id);
    }
    $values = array_merge($values, array_intersect_key($_POST, array_flip($names)));
}

$defs = property_defs();
$title = $property ? 'Edit ' . $property['name'] : 'New property';
layout_start($title, ['zone' => 'admin', 'active' => '/admin/properties']);
page_head($title);
if ($errors) echo '<div class="flash err" role="alert">Please fix the highlighted fields.</div>';
?>
<form method="post" class="form stack">
  <?= csrf_field() ?>
  <fieldset class="card"><legend>Basics</legend><div class="grid-2"><?= fields($defs, PROPERTY_GROUPS['basics'], $values, $errors) ?></div></fieldset>
  <fieldset class="card"><legend>Contact & location</legend><div class="grid-2"><?= fields($defs, PROPERTY_GROUPS['contact'], $values, $errors) ?></div></fieldset>
  <fieldset class="card"><legend>Stay rules</legend><div class="grid-2"><?= fields($defs, PROPERTY_GROUPS['stay'], $values, $errors) ?></div></fieldset>
  <fieldset class="card"><legend>Taxes, deposit & policies</legend><div class="grid-2"><?= fields($defs, PROPERTY_GROUPS['policies'], $values, $errors) ?></div></fieldset>
  <fieldset class="card"><legend>Brand colours</legend><p class="muted small">The logo is uploaded from the property's dashboard (Settings → Branding).</p><div class="grid-2"><?= fields($defs, PROPERTY_GROUPS['branding'], $values, $errors) ?></div></fieldset>
  <div class="form-actions sticky"><button class="btn pri" type="submit"><?= $property ? 'Save changes' : 'Create property' ?></button><a class="btn ghost" href="<?= $property ? '/admin/properties/' . (int)$id : '/admin/properties' ?>">Cancel</a></div>
</form>
<?php layout_end();
