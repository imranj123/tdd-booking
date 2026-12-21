<?php
declare(strict_types=1);

// Add or edit a rate season. Overlapping seasons for the same room type are rejected.
$pid = tenant_id();
$p = current_property();
$id = isset($params['id']) ? (int)$params['id'] : null;
$s = $id ? scoped_find('rate_seasons', $id) : null;
if ($id && !$s) abort(404);
$self = $s ? '/dashboard/rates/seasons/' . $s['id'] : '/dashboard/rates/seasons/new';

$values = $s ?? ['min_nights' => 1, 'room_type_id' => query('room_type')];
$errors = [];
if (is_post()) {
    [$data, $errors] = validate_season($pid, $_POST, $s ? (int)$s['id'] : null);
    if (!$errors) {
        $meta = $data;
        if ($s) {
            scoped_update('rate_seasons', (int)$s['id'], $data);
            $before = array_intersect_key($s, $data);
            log_activity('rates.season_updated', ['property_id' => $pid, 'entity_type' => 'rate_season', 'entity_id' => (int)$s['id'], 'meta' => ['from' => $before, 'to' => $meta]]);
            flash("Season \"{$data['name']}\" saved.");
        } else {
            $newId = scoped_insert('rate_seasons', $data + ['created_at' => now(), 'updated_at' => now()]);
            log_activity('rates.season_created', ['property_id' => $pid, 'entity_type' => 'rate_season', 'entity_id' => $newId, 'meta' => $meta]);
            flash("Season \"{$data['name']}\" added.");
        }
        channel_note_change($pid, 'rates', $data['start_date'] ?? date('Y-m-d'), add_days($data['end_date'] ?? date('Y-m-d'), 1));
        redirect('/dashboard/rates');
    }
    $values = array_merge($values, $_POST);
}

$defs = season_defs(scoped_rows('room_types', '1 = 1', [], 'is_active DESC, sort_order, id'));
foreach (['nightly_rate', 'weekend_rate', 'extra_adult_rate', 'extra_child_rate'] as $f) $defs[$f]['label'] .= ' (' . $p['currency'] . ')';
$defs['weekend_rate']['help'] = 'Used on ' . implode(' and ', array_map(fn($d) => WEEKDAY_NAMES[$d], weekend_nights($p)) ?: ['no']) . ' nights. Leave empty to use the nightly rate every night.';
$values['room_type_id'] = (string)($values['room_type_id'] ?? '');

layout_start($s ? 'Edit season' : 'New season', ['zone' => 'dashboard', 'active' => '/dashboard/rates']);
page_head($s ? 'Edit season' : 'New season', 'Seasons for the same room type can\'t overlap. An "all room types" season can\'t overlap any other season.', '<a class="btn ghost" href="/dashboard/rates">Back to rates</a>');
if ($errors) echo '<div class="flash err" role="alert">' . h($errors['start_date'] ?? 'Please fix the highlighted fields.') . '</div>';
?>
<form method="post" action="<?= h($self) ?>" class="card form">
  <?= csrf_field() ?>
  <div class="grid-2"><?= fields($defs, ['name', 'room_type_id'], $values, $errors) ?></div>
  <div class="grid-2"><?= fields($defs, ['start_date', 'end_date'], $values, $errors) ?></div>
  <div class="grid-3"><?= fields($defs, ['nightly_rate', 'weekend_rate', 'min_nights'], $values, $errors) ?></div>
  <div class="grid-2"><?= fields($defs, ['extra_adult_rate', 'extra_child_rate'], $values, $errors) ?></div>
  <div class="form-actions"><button class="btn pri" type="submit"><?= $s ? 'Save season' : 'Add season' ?></button></div>
</form>
<?php layout_end();
