<?php
declare(strict_types=1);

// Global amenities list. Properties tick these per room type.
$defs = [
    'name' => ['label' => 'Name', 'required' => true, 'maxlen' => 100],
    'icon' => ['label' => 'Icon key', 'maxlen' => 50, 'help' => 'Short key for the booking page icon, like wifi or pool.'],
    'category' => ['label' => 'Category', 'type' => 'select', 'options' => AMENITY_CATEGORIES, 'required' => true],
    'sort_order' => ['label' => 'Order', 'type' => 'int', 'min' => 0, 'max' => 9999, 'default' => 0],
];
$errors = [];
$values = ['category' => 'room', 'sort_order' => 0];
$editing = query('edit') !== '' ? row('SELECT * FROM amenities WHERE id = ?', [(int)query('edit')]) : null;
if ($editing) $values = $editing;

if (is_post()) {
    $do = post('do');
    if ($do === 'toggle') {
        $a = row('SELECT * FROM amenities WHERE id = ?', [(int)post('id')]);
        if (!$a) abort(404);
        q('UPDATE amenities SET is_active = 1 - is_active WHERE id = ?', [$a['id']]);
        log_activity('amenity.' . ($a['is_active'] ? 'hidden' : 'shown'), ['entity_type' => 'amenity', 'entity_id' => (int)$a['id'], 'meta' => ['name' => $a['name']]]);
        flash($a['is_active'] ? "{$a['name']} is hidden. Rooms that had it keep it until they're edited." : "{$a['name']} is shown again.");
        redirect('/admin/amenities');
    }
    $id = (int)post('id');
    $existing = $id ? row('SELECT * FROM amenities WHERE id = ?', [$id]) : null;
    if ($id && !$existing) abort(404);
    [$data, $errors] = validate_fields($defs, array_keys($defs), $_POST);
    if (!$errors && val('SELECT id FROM amenities WHERE name = ? AND id <> ?', [$data['name'], $id])) $errors['name'] = 'That amenity already exists.';
    if (!$errors) {
        $data['sort_order'] = (int)($data['sort_order'] ?? 0);
        if ($existing) {
            update_where('amenities', $data, 'id = ?', [$id]);
            log_activity('amenity.updated', ['entity_type' => 'amenity', 'entity_id' => $id, 'meta' => $data]);
        } else {
            $id = insert('amenities', $data + ['created_at' => now()]);
            log_activity('amenity.created', ['entity_type' => 'amenity', 'entity_id' => $id, 'meta' => $data]);
        }
        flash('Saved.');
        redirect('/admin/amenities');
    }
    $values = $_POST;
    $editing = $existing;
}

$all = rows('SELECT a.*, (SELECT COUNT(*) FROM room_type_amenities r WHERE r.amenity_id = a.id) AS used FROM amenities a ORDER BY FIELD(category, \'room\', \'bathroom\', \'view\', \'property\'), sort_order, name');

layout_start('Amenities', ['zone' => 'admin']);
page_head('Amenities', 'The list properties pick from for each room type.');
?>
<div class="grid-main">
<div class="table-wrap card">
<table class="table">
  <thead><tr><th>Amenity</th><th>Category</th><th>Icon</th><th class="num">Rooms</th><th></th></tr></thead>
  <tbody><?php foreach ($all as $a): ?>
    <tr class="<?= $a['is_active'] ? '' : 'muted' ?>">
      <td><b><?= h($a['name']) ?></b><?= $a['is_active'] ? '' : ' ' . badge('Hidden') ?></td>
      <td><?= h(AMENITY_CATEGORIES[$a['category']]) ?></td>
      <td><code><?= h($a['icon'] ?? '') ?></code></td>
      <td class="num"><?= (int)$a['used'] ?></td>
      <td class="nowrap"><a class="btn sm" href="/admin/amenities?edit=<?= (int)$a['id'] ?>">Edit</a>
        <form method="post" action="/admin/amenities" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="toggle"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><button class="btn sm ghost" type="submit"><?= $a['is_active'] ? 'Hide' : 'Show' ?></button></form></td>
    </tr>
  <?php endforeach; ?></tbody>
</table>
</div>
<form method="post" action="/admin/amenities" class="card form">
  <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)($editing['id'] ?? 0) ?>">
  <h2><?= $editing ? 'Edit ' . h($editing['name']) : 'Add amenity' ?></h2>
  <?= fields($defs, array_keys($defs), $values, $errors) ?>
  <div class="form-actions"><button class="btn pri" type="submit"><?= $editing ? 'Save' : 'Add amenity' ?></button><?php if ($editing): ?> <a class="btn ghost" href="/admin/amenities">Cancel</a><?php endif; ?></div>
</form>
</div>
<?php layout_end();
